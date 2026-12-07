<?php

namespace Mox3\Utils\Tests\E2E;

use Illuminate\Support\Facades\DB;
use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\Postgres\ConnectionConfig;
use Mox3\Utils\DbSync\Postgres\PgBinaries;
use Mox3\Utils\DbSync\Postgres\PgCatalog;
use Mox3\Utils\DbSync\Postgres\PgCommands;
use Mox3\Utils\DbSync\Postgres\PgEndpoint;
use Mox3\Utils\DbSync\Postgres\PgPassFile;
use Mox3\Utils\DbSync\Postgres\PgResult;
use Mox3\Utils\DbSync\Postgres\PgRunner;
use Mox3\Utils\DbSync\Postgres\Preflight;
use Mox3\Utils\DbSync\Postgres\PreflightResult;
use Mox3\Utils\DbSync\Postgres\SourceClient;
use Mox3\Utils\DbSync\SshTunnel;

class SourceClientTest extends E2ETestCase
{
    private const PLAIN = 'plain_login';

    private const PLAIN_PASSWORD = 'plain-login-password';

    public function test_facts_over_direct(): void
    {
        $this->assertFixtureFacts($this->client()->facts());
    }

    public function test_facts_over_ssh(): void
    {
        [$bin, $psLog] = $this->makePsWrappers();
        $log = $this->installSshShim($bin);
        $this->setProductionEnv(['ACCESS' => 'ssh', 'SSH' => 'deploy@db.example.com']);
        $client = $this->client();

        $this->assertFixtureFacts($client->facts());
        $major = PgBinaries::parseMajor((string) shell_exec(escapeshellarg(self::$local->binDir.'/psql').' --version'));
        $this->assertSame(['pg_dump' => $major, 'psql' => $major], $client->remoteVersions());

        $this->assertStringContainsString('-- deploy@db.example.com bash -s', (string) file_get_contents($log));
        $this->assertPsLogClean($psLog, [self::SOURCE_PASSWORD]);
        $this->assertFileHasNoSecrets($log, [self::SOURCE_PASSWORD]);
        $this->assertSame([], glob($this->remoteTmpDir().'/*'));
    }

    public function test_facts_over_tunnel(): void
    {
        $this->installSshShim();
        $port = PgCluster::freePort();
        $remote = '127.0.0.1:'.self::$production->port();
        $this->setProductionEnv(['ACCESS' => 'tunnel', 'SSH' => 'deploy@db.example.com', 'TUNNEL_REMOTE' => $remote, 'TUNNEL_LOCAL_PORT' => $port]);
        config(['database.connections.production.port' => 1]); // must not be used
        $tunnel = new SshTunnel('deploy@db.example.com', $remote, $port);

        $tunnel->open();
        try {
            $this->assertFixtureFacts($this->client()->facts());
        } finally {
            $tunnel->close();
        }
    }

    public function test_a_write_through_the_source_session_fails(): void
    {
        $this->sourceSql('GRANT INSERT ON public.migrations TO '.self::SOURCE_USER);
        $this->sourceSql('GRANT USAGE ON SEQUENCE public.migrations_id_seq TO '.self::SOURCE_USER);
        $write = "INSERT INTO public.migrations (migration, batch) VALUES ('written', 9) RETURNING to_jsonb(id)";
        $this->installSshShim();

        foreach ([[], ['ACCESS' => 'ssh', 'SSH' => 'deploy@db.example.com']] as $env) {
            $this->setProductionEnv($env);
            try {
                $this->client()->query($write);
                $this->fail('The write went through.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('read-only transaction', $e->getMessage());
            }
        }

        $this->assertSame('3', $this->sourceSql('SELECT count(*) FROM public.migrations'));
    }

    public function test_empty_output_is_a_failure(): void
    {
        $this->expectExceptionMessage('returned nothing');

        $this->client()->query('SELECT 1 WHERE false');
    }

    public function test_connection_errors_throw_on_every_call(): void
    {
        $this->installSshShim();

        foreach ([[], ['ACCESS' => 'ssh', 'SSH' => 'deploy@db.example.com']] as $env) {
            $this->setProductionEnv($env);
            $client = $this->client(password: 'wrong-password');
            foreach ([$client->systemId(...), $client->facts(...)] as $call) {
                try {
                    $call();
                    $this->fail('No error.');
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('password authentication failed', $e->getMessage());
                    $this->assertStringNotContainsString('wrong-password', $e->getMessage());
                }
            }
        }
    }

    public function test_plain_login_without_pg_control_system(): void
    {
        $this->createPlainLogin();
        $this->assertSame(self::$production->sql('SELECT system_identifier FROM pg_control_system()'), $this->plainClient()->systemId());

        $this->sourceSql('REVOKE EXECUTE ON FUNCTION pg_control_system() FROM PUBLIC');
        $this->installSshShim();

        foreach ([[], ['ACCESS' => 'ssh', 'SSH' => 'deploy@db.example.com']] as $env) {
            $this->setProductionEnv($env);
            $facts = $this->plainClient()->facts();

            $this->assertNull($facts['system_id']);
            $this->assertSame(self::PLAIN, $facts['user']);
            $this->assertFalse($facts['superuser']);
            $this->assertFalse($facts['bypassrls']);
            $this->assertSame(['app_owner', 'app_ro', 'app_rw'], $facts['required_roles']);
            $this->assertContains('app', $facts['unreadable']['schemas']);
            $this->assertContains('"Mixed Case"."Order Items"', $facts['unreadable']['tables']);
            $this->assertContains('billing.invoice_numbers', $facts['unreadable']['sequences']);
            $this->assertNotContains('public', $facts['unreadable']['schemas']);
        }

        // The structure does not depend on who reads it.
        $this->assertSame($this->client()->facts()['inventory'], $facts['inventory']);
    }

    public function test_unreadable_objects_are_exactly_those_not_granted(): void
    {
        $this->createPlainLogin();
        $this->sourceSql('GRANT pg_read_all_data TO '.self::PLAIN);
        $none = ['schemas' => [], 'tables' => [], 'sequences' => [], 'large_objects' => 0];
        $this->assertEquals($none, $this->plainClient()->facts()['unreadable']);

        $this->sourceSql("SELECT lo_from_bytea(424242, 'x'); SELECT lo_from_bytea(424243, 'x'); GRANT SELECT ON LARGE OBJECT 424243 TO PUBLIC");
        $this->assertSame(1, $this->plainClient()->facts()['unreadable']['large_objects']);
        $this->assertSame(0, $this->client('prod_root', self::$production->password)->facts()['unreadable']['large_objects']);
    }

    public function test_required_roles_include_the_bootstrap_superuser_and_not_an_extension_vendor(): void
    {
        $this->sourceSql('CREATE ROLE vendor SUPERUSER; SET ROLE vendor; CREATE EXTENSION hstore SCHEMA public; CREATE EXTENSION citext SCHEMA public;');
        $facts = $this->client()->facts();
        $this->assertSame(['app_owner', 'app_ro', 'app_rw'], $facts['required_roles']);
        $this->assertSame(['citext', 'hstore'], $facts['extensions']);
        $this->assertSame([], preg_grep('/hstore|citext|vendor/', preg_grep('/^extension/', $facts['inventory'], PREG_GREP_INVERT)));

        foreach ([
            'CREATE TABLE public.by_root (id int)' => 'DROP TABLE public.by_root',
            "CREATE TYPE public.by_root AS ENUM ('a')" => 'DROP TYPE public.by_root',
            'GRANT SELECT ON sales.orders TO prod_root' => 'REVOKE ALL ON sales.orders FROM prod_root',
            'GRANT SELECT (id) ON sales.orders TO prod_root' => 'REVOKE SELECT (id) ON sales.orders FROM prod_root',
            'CREATE POLICY by_root ON sales.leads TO prod_root USING (true)' => 'DROP POLICY by_root ON sales.leads',
            "SELECT lo_from_bytea(424242, 'x')" => 'SELECT lo_unlink(424242)',
            'ALTER DEFAULT PRIVILEGES REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC' => 'ALTER DEFAULT PRIVILEGES GRANT EXECUTE ON FUNCTIONS TO PUBLIC',
        ] as $do => $undo) {
            $this->sourceSql($do);
            $this->assertSame(['app_owner', 'app_ro', 'app_rw', 'prod_root'], $this->client()->facts()['required_roles'], $do);
            $this->sourceSql($undo);
            $this->assertSame(['app_owner', 'app_ro', 'app_rw'], $this->client()->facts()['required_roles'], $undo);
        }
    }

    public function test_required_roles_match_what_pg_dump_writes_for_grants_on_extension_members(): void
    {
        $this->sourceSql('CREATE EXTENSION hstore SCHEMA public; CREATE ROLE ext_user; GRANT EXECUTE ON FUNCTION public.hstore_in(cstring) TO ext_user');

        $this->assertStringContainsString('TO ext_user', $this->pgDump('prod_root', self::$production->password)->stdout);
        $this->assertContains('ext_user', $this->client()->facts()['required_roles']);
    }

    public function test_required_roles_ignore_unrelated_roles(): void
    {
        $this->sourceSql('CREATE ROLE bystander; GRANT TEMPORARY ON DATABASE source_app TO bystander; GRANT app_ro TO bystander');
        $facts = $this->client()->facts();

        $this->assertSame(['app_owner', 'app_ro', 'app_rw'], $facts['required_roles']);
        $this->assertSame(['app_owner', 'app_ro', 'app_rw', 'bystander'], $facts['database_roles']);
        $this->assertContains(['app_ro', 'bystander'], $facts['memberships']);
    }

    public function test_required_roles_ignore_temp_tables(): void
    {
        config(['database.connections.production' => ['username' => 'temp_user', 'password' => 'temp-user-password'] + config('database.connections.production')]);
        self::$production->sql("CREATE ROLE temp_user LOGIN PASSWORD 'temp-user-password'; GRANT TEMPORARY ON DATABASE source_app TO temp_user");
        DB::connection('production')->statement('CREATE TEMPORARY TABLE scratch (id int)');

        $this->assertSame(['app_owner', 'app_ro', 'app_rw'], $this->client(self::SOURCE_USER, self::SOURCE_PASSWORD)->facts()['required_roles']);
    }

    /** The readability check and the real pg_dump agree about tables that belong to an extension. */
    public function test_extension_tables_agree_with_pg_dump(): void
    {
        $this->createPlainLogin();
        $schemas = 'public, app, billing, sales, inventory, reporting, "Mixed Case"';
        $plain = self::PLAIN;
        self::$production->sql("ALTER ROLE {$plain} BYPASSRLS");
        $this->sourceSql("GRANT USAGE ON SCHEMA {$schemas} TO {$plain}; GRANT SELECT ON ALL TABLES IN SCHEMA {$schemas} TO {$plain}; GRANT SELECT ON ALL SEQUENCES IN SCHEMA {$schemas} TO {$plain};"
            .'CREATE EXTENSION hstore SCHEMA public; CREATE SCHEMA hidden; CREATE TABLE hidden.member (id int); ALTER EXTENSION hstore ADD TABLE hidden.member');
        $member = "(SELECT 'hidden.member'::regclass)";

        foreach ([
            'member' => 'SELECT 1',
            'member with a grant' => 'GRANT INSERT ON hidden.member TO app_ro',
            'member with a policy' => 'CREATE POLICY x ON hidden.member USING (true)',
            'member with row security' => 'ALTER TABLE hidden.member ENABLE ROW LEVEL SECURITY',
            'config table' => "UPDATE pg_extension SET extconfig = ARRAY[{$member}]::oid[], extcondition = ARRAY[''] WHERE extname = 'hstore'",
            'config table, readable' => "GRANT USAGE ON SCHEMA hidden TO {$plain}; GRANT SELECT ON hidden.member TO {$plain}",
        ] as $step => $sql) {
            $this->sourceSql($sql);
            $unreadable = $this->plainClient()->facts()['unreadable'];
            $dump = $this->pgDump(self::PLAIN, self::PLAIN_PASSWORD);
            $this->assertSame($dump->ok(), $unreadable['schemas'] === [] && $unreadable['tables'] === [], "{$step}: ".$dump->stderr.json_encode($unreadable));
        }
        $this->assertTrue($dump->ok());
    }

    public function test_rls_tables_for_a_read_all_login(): void
    {
        $this->createPlainLogin();
        self::$production->sql('GRANT pg_read_all_data TO '.self::PLAIN);
        $tables = ['app.documents', 'billing.private_notes'];
        $access = $this->access(self::PLAIN, self::PLAIN_PASSWORD);

        $facts = $this->plainClient()->facts();
        $this->assertSame($tables, $facts['rls_tables']);
        $this->assertStringContainsString('row-level security', $this->pgDump(self::PLAIN, self::PLAIN_PASSWORD)->stderr);
        foreach ([$this->preflight($facts, $access), Preflight::dumpOnly($facts, $this->clients(), $access)] as $result) {
            $this->assertCount(1, $result->problems);
            $this->assertStringContainsString(implode(', ', $tables), $result->problems[0]);
        }

        // BYPASSRLS does not come through membership.
        self::$production->sql('CREATE ROLE bypasser BYPASSRLS; GRANT bypasser TO '.self::PLAIN);
        $this->assertSame($tables, $this->plainClient()->facts()['rls_tables']);

        self::$production->sql('ALTER ROLE '.self::PLAIN.' BYPASSRLS');
        $facts = $this->plainClient()->facts();
        $this->assertSame([], $facts['rls_tables']);
        $this->assertTrue($this->pgDump(self::PLAIN, self::PLAIN_PASSWORD)->ok());
        $this->assertSame([], $this->preflight($facts, $access)->problems);
        $this->assertSame([], Preflight::dumpOnly($facts, $this->clients(), $access)->problems);
    }

    public function test_rls_tables_for_a_plain_owner(): void
    {
        $owner = fn (): array => $this->client('app_owner', self::productionPassword('app_owner'))->facts()['rls_tables'];
        $this->assertSame([], $owner());

        $this->sourceSql('ALTER TABLE app.documents FORCE ROW LEVEL SECURITY');

        $this->assertSame(['app.documents'], $owner());
        $this->assertSame([], $this->client('prod_root', self::$production->password)->facts()['rls_tables']);
    }

    public function test_the_fixture_passes_preflight_and_missing_role_sql_works(): void
    {
        $facts = $this->client()->facts();
        $this->assertSame([], $this->preflight($facts)->problems);
        $this->assertSame([], $this->preflight($facts)->warnings);

        self::$production->sql('CREATE ROLE "odd ""role" NOINHERIT CREATEDB; ALTER ROLE "odd ""role" SET search_path = app, "Mixed Case"; GRANT app_ro TO "odd ""role"; GRANT "odd ""role" TO app_rw');
        $this->sourceSql('GRANT SELECT ON sales.orders TO "odd ""role"');
        $facts = $this->client()->facts();
        $problems = $this->preflight($facts)->problems;
        $this->assertCount(1, $problems);

        self::$local->sql(substr($problems[0], (int) strpos($problems[0], "\nCREATE ROLE")));
        $this->assertSame([], $this->preflight($facts)->problems);
        $this->assertSame([], $this->preflight($facts)->warnings);
    }

    public function test_preflight_refuses_the_same_cluster(): void
    {
        $local = PgCatalog::decode(self::$production->sql("SET search_path = pg_catalog;\n".PgCatalog::localFacts(self::SOURCE_DB)));
        $local['system_id'] = self::$production->sql('SELECT system_identifier FROM pg_control_system()');
        $result = Preflight::import($this->client()->facts(), $local, $this->clients(), $this->access(), []);

        $this->assertStringContainsString('same cluster', implode("\n", $result->problems));
    }

    public function test_source_facts_of_a_database_without_public(): void
    {
        $this->sourceSql('DROP SCHEMA public CASCADE');

        $this->assertFalse($this->client()->facts()['has_public']);
    }

    public function test_inventory_sees_structure_owners_grants_and_policies(): void
    {
        $inventory = $this->client()->facts()['inventory'];

        foreach ([
            'schema app owner app_owner',
            'schema "Mixed Case" owner app_owner',
            'table sales.orders owner app_owner',
            'sequence billing.invoice_numbers owner app_owner',
            'materialized view reporting.daily_totals owner app_owner',
            'function billing.count_private_notes() grant EXECUTE to app_ro',
            'type app.order_status owner app_owner',
            'type app.order_status grant USAGE to PUBLIC',
            'table app.customers column email grant SELECT to app_ro',
            'table app.documents row security true, forced false',
            'table sales.leads row security false, forced false',
            'policy documents_read on app.documents r permissive to app_ro using published check ',
            'policy leads_own on sales.leads * permissive to PUBLIC using owner_name=CURRENT_USER check ',
            'trigger products_stock on inventory.products',
            'constraint orders_total_check c on sales.orders',
            'index orders_unpaid on sales.orders',
            'extension plpgsql',
        ] as $line) {
            $this->assertContains($line, $inventory);
        }
        $this->assertNotEmpty(preg_grep('/^default acl for role app_owner in schema app on tables grant SELECT to app_ro$/', $inventory));
        $this->assertNotContains('function billing.count_private_notes() grant EXECUTE to PUBLIC', $inventory);
        $this->assertSame([], preg_grep('/pg_catalog|information_schema|pg_toast/', $inventory));

        $sorted = $inventory;
        sort($sorted, SORT_STRING);
        $this->assertSame($sorted, $inventory);

        $before = $inventory;
        $this->sourceSql('ALTER TABLE app.documents FORCE ROW LEVEL SECURITY; ALTER POLICY documents_read ON app.documents USING (NOT published)');
        $this->assertNotSame($before, $this->client()->facts()['inventory']);
    }

    public function test_inventory_survives_a_restore_that_rewrites_policy_expressions(): void
    {
        $this->sourceSql(<<<'SQL'
            CREATE TABLE app.states (state varchar(10), kind app.order_status, n numeric(10,2));
            CREATE POLICY p ON app.states USING (state IN ('a', 'b') AND kind IN ('new', 'paid') AND n::numeric(5,1) > 1);
            CREATE POLICY q ON app.states USING (state = 'a');
            SQL);
        $one = preg_grep('/policy p /', $this->client()->facts()['inventory']);
        $text = $this->sourceSql("SELECT pg_get_expr(polqual, polrelid) FROM pg_policy WHERE polname = 'p'");
        $this->sourceSql("ALTER POLICY p ON app.states USING ({$text})");

        $this->assertNotSame($text, $this->sourceSql("SELECT pg_get_expr(polqual, polrelid) FROM pg_policy WHERE polname = 'p'"));
        $this->assertSame($one, preg_grep('/policy p /', $this->client()->facts()['inventory']));
    }

    public function test_inventory_can_ignore_maintain(): void
    {
        $this->sourceSql('GRANT ALL ON sales.orders TO app_ro');
        $with = $this->client()->query(PgCatalog::inventory());
        $without = $this->client()->query(PgCatalog::inventory(true));

        $this->assertSame(
            (int) self::$production->sql('SHOW server_version_num') >= 170000 ? ['table sales.orders grant MAINTAIN to app_ro'] : [],
            array_values(array_diff($with, $without)),
        );
    }

    public function test_local_facts(): void
    {
        $this->localSql("SELECT pg_create_logical_replication_slot('a_slot', 'pgoutput')");
        $this->localSql("CREATE SUBSCRIPTION a_sub CONNECTION 'host=127.0.0.1 dbname=none' PUBLICATION p WITH (connect = false, slot_name = NONE)");
        $this->localSql("BEGIN; CREATE TABLE t (id int); PREPARE TRANSACTION 'a_gid'");
        self::$local->sql("CREATE DATABASE mox3sync_abc_old; CREATE DATABASE mox3syncer; ALTER ROLE app_ro SET search_path = app, \"Mixed Case\"");

        try {
            $facts = $this->localFacts(self::LOCAL_DB);
        } finally {
            $this->localSql('DROP SUBSCRIPTION a_sub');
        }

        $this->assertTrue($facts['superuser']);
        $this->assertSame('local_root', $facts['user']);
        $this->assertSame('127.0.0.1', $facts['server_addr']);
        $this->assertSame('app_owner', $facts['database']['owner']);
        $this->assertSame((int) self::$local->sql("SELECT oid FROM pg_database WHERE datname = 'local_app'"), $facts['database']['oid']);
        $this->assertSame('UTF8', $facts['database']['encoding']);
        $this->assertSame('c', $facts['database']['locale_provider']);
        $this->assertSame('C', $facts['database']['collate']);
        $this->assertContains(['role' => null, 'config' => ['search_path=app, "Mixed Case", public', 'statement_timeout=45s']], $facts['database']['settings']);
        $this->assertContains(['role' => 'app_ro', 'config' => ['work_mem=5MB']], $facts['database']['settings']);
        $grants = array_map(static fn (array $a): string => "{$a['grantee']} {$a['privilege']}", $facts['database']['acl']);
        $this->assertContains('app_rw TEMPORARY', $grants);
        $this->assertNotContains(' CONNECT', $grants);
        $this->assertSame(['a_gid'], $facts['prepared_transactions']);
        $this->assertSame(['a_slot'], $facts['logical_slots']);
        $this->assertSame(['a_sub'], $facts['subscriptions']);
        $this->assertSame(['mox3sync_abc_old'], $facts['leftovers']);
        $this->assertContains('hstore', $facts['available_extensions']);
        $this->assertSame('app, "Mixed Case"', $facts['roles']['app_ro']['search_path']);
        $this->assertTrue($facts['roles']['app_ro']['login']);
        $this->assertArrayHasKey('pg_read_all_data', $facts['roles']);
        $this->assertContains(['app_ro', 'app_rw'], $facts['memberships']);
    }

    public function test_local_facts_list_open_connections(): void
    {
        DB::statement("SET application_name = 'a laravel app'");

        $connections = $this->localFacts(self::LOCAL_DB)['connections'];

        $this->assertCount(1, $connections);
        $this->assertSame(['app_owner', 'a laravel app', '127.0.0.1'], [$connections[0]['user'], $connections[0]['application'], $connections[0]['client']]);
        $this->assertIsInt($connections[0]['pid']);
    }

    public function test_hostile_and_overlong_database_names(): void
    {
        $name = "x'; DROP DATABASE local_app; --\\\" :foo :'bar'";
        self::$local->sql('CREATE DATABASE '.PgCatalog::ident($name));
        $this->assertSame($name, $this->localFacts($name)['database']['name']);

        $long = str_repeat('n', 63);
        self::$local->sql('CREATE DATABASE '.PgCatalog::ident($long));
        $this->assertNotNull($this->localFacts($long)['database']);
        $this->assertNull($this->localFacts($long.'n')['database']);
        $this->assertLocalUntouched();
    }

    private function assertFixtureFacts(array $facts): void
    {
        $this->assertSame(intdiv((int) self::$production->sql('SHOW server_version_num'), 10000), $facts['major']);
        $this->assertSame(self::SOURCE_USER, $facts['user']);
        $this->assertFalse($facts['superuser']);
        $this->assertTrue($facts['bypassrls']);
        $this->assertTrue($facts['read_only']);
        $this->assertTrue($facts['has_public']);
        $this->assertSame(['app_owner', 'app_ro', 'app_rw'], $facts['required_roles']);
        $this->assertSame(['app_owner', 'app_ro', 'app_rw'], $facts['database_roles']);
        $this->assertContains(['app_rw', 'app_owner'], $facts['memberships']);
        $this->assertContains(['pg_read_all_data', self::SOURCE_USER], $facts['memberships']);
        $this->assertTrue($facts['roles'][self::SOURCE_USER]['bypassrls']);
        $this->assertSame(
            ['bypassrls' => false, 'createdb' => false, 'createrole' => false, 'inherit' => true, 'login' => true, 'search_path' => null, 'superuser' => false],
            (static function (array $a): array { ksort($a); return $a; })($facts['roles']['app_ro']),
        );
        $this->assertArrayNotHasKey('pg_monitor', $facts['roles']);
        $this->assertSame(self::SOURCE_DB, $facts['database']['name']);
        $this->assertSame('UTF8', $facts['database']['encoding']);
        $this->assertContains(['role' => 'app_rw', 'config' => ['search_path=sales, app, public']], $facts['database']['settings']);
        $this->assertSame([], $facts['unreadable']['schemas']);
        $this->assertSame([], $facts['unreadable']['tables']);
        $this->assertSame([], $facts['unreadable']['sequences']);
        $this->assertSame(0, $facts['unreadable']['large_objects']);
        $this->assertSame([], $facts['rls_tables']);
        $this->assertSame([], $facts['extensions']);
        $this->assertSame([], $facts['foreign_servers']);
        $this->assertFalse($facts['pg_cron']);
        $this->assertContains('table sales.orders owner app_owner', $facts['inventory']);
        $this->assertSame(self::$production->sql('SELECT system_identifier FROM pg_control_system()'), $facts['system_id']);
    }

    private function createPlainLogin(): void
    {
        self::$production->sql('CREATE ROLE '.self::PLAIN.' LOGIN PASSWORD '.PgCluster::quoteLiteral(self::PLAIN_PASSWORD));
    }

    private function plainClient(): SourceClient
    {
        return $this->client(self::PLAIN, self::PLAIN_PASSWORD);
    }

    private function client(?string $user = null, ?string $password = null): SourceClient
    {
        $runner = new PgRunner;

        return new SourceClient($this->access($user, $password), new PgBinaries(config('mox3-utils.postgres.bin_dir'), $runner), $runner);
    }

    private function access(?string $user = null, ?string $password = null): AccessSettings
    {
        $config = array_filter(['username' => $user, 'password' => $password]) + config('database.connections.production');

        return AccessSettings::fromConnection('production', ConnectionConfig::parse($config), env(...));
    }

    private function preflight(array $source, ?AccessSettings $access = null): PreflightResult
    {
        $local = $this->localFacts(self::LOCAL_DB);
        $local['system_id'] = PgCatalog::decode(self::$local->sql(PgCatalog::systemId()));

        return Preflight::import($source, $local, $this->clients(), $access ?? $this->access(), []);
    }

    /** @return array<string, int> */
    private function clients(): array
    {
        $set = (new PgBinaries(self::$local->binDir, new PgRunner))->sets()[0];

        return array_fill_keys(['psql', 'pg_dump', 'pg_restore'], $set->major);
    }

    private function localFacts(string $database): array
    {
        return PgCatalog::decode(self::$local->sql("SET search_path = pg_catalog;\n".PgCatalog::localFacts($database)));
    }

    private function pgDump(string $user, string $password): PgResult
    {
        $passFile = PgPassFile::create($password);
        $endpoint = new PgEndpoint('127.0.0.1', self::$production->port(), $user, $password, self::SOURCE_DB, 'disable');

        return (new PgRunner)->run(
            [self::$production->binDir.'/pg_dump', '-w'],
            PgCommands::env($endpoint, $passFile->path(), true),
            throw: false,
        );
    }
}
