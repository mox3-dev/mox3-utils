<?php

namespace Mox3\Utils\Tests\E2E;

use Mox3\Utils\DbSync\Postgres\DumpFile;
use Mox3\Utils\DbSync\Postgres\Interrupted;
use Mox3\Utils\DbSync\Postgres\LocalAdmin;
use Mox3\Utils\DbSync\Postgres\PgBinaries;
use Mox3\Utils\DbSync\Postgres\PgBinarySet;
use Mox3\Utils\DbSync\Postgres\PgCatalog;
use Mox3\Utils\DbSync\Postgres\PgCommands;
use Mox3\Utils\DbSync\Postgres\PgEndpoint;
use Mox3\Utils\DbSync\Postgres\PgPassFile;
use Mox3\Utils\DbSync\Postgres\PgRunner;
use Mox3\Utils\DbSync\Postgres\Staging;

class LocalAdminTest extends E2ETestCase
{
    private ?PgRunner $runner = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runner = new PgRunner;
    }

    public function test_staging_restores_and_checks_without_touching_the_live_database(): void
    {
        [$admin, $staging, $source] = $this->restored();

        $this->assertMatchesRegularExpression('/^mox3sync_[0-9a-f]{12}_new$/', $staging->name);
        $admin->checkInventory($staging, $source['inventory'], false);
        $admin->checkLogin($staging, $this->appLogin());
        $this->assertSame('400', self::$local->sql('SELECT count(*) FROM sales.orders', $staging->name));
        $this->assertSame(self::CANARY, $this->localSql('SELECT note FROM public.local_canary'));

        $this->assertNull($admin->discard($staging));
        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_backup_is_a_verified_dump_with_every_row(): void
    {
        $this->localSql('ALTER TABLE sales.orders ENABLE ROW LEVEL SECURITY; ALTER TABLE sales.orders FORCE ROW LEVEL SECURITY');
        $file = DumpFile::create($this->workDir, self::LOCAL_DB);
        $admin = $this->admin();
        $admin->facts(self::LOCAL_DB);

        $admin->backup(self::LOCAL_DB, $file, $this->binaries());

        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $sql = $this->runner->run([self::$local->binDir.'/pg_restore', '-f', '-', $file])->stdout;
        $this->assertStringContainsString(self::CANARY, $sql);
        $this->assertStringContainsString("1\tlocal order", $sql);
    }

    public function test_backup_needs_a_superuser_and_leaves_no_partial_file(): void
    {
        $file = DumpFile::create($this->workDir, self::LOCAL_DB);
        $admin = $this->admin(login: 'app_owner');
        $admin->facts(self::LOCAL_DB);
        $this->assertFails('not a superuser', fn () => $admin->backup(self::LOCAL_DB, $file, $this->binaries()));
        $this->assertSame(0, filesize($file));

        $admin = $this->admin();
        $admin->facts(self::LOCAL_DB);
        $bin = $this->wrap('pg_dump', 'echo half > "${@: -1}"; echo broken >&2; exit 1');
        $this->assertFails('broken', fn () => $admin->backup(self::LOCAL_DB, $file, new PgBinarySet($bin, $this->binaries()->major)));
        $this->assertFileDoesNotExist($file);

        touch($file);
        $bin = $this->wrap('pg_dump', 'file="${@: -1}"; "$real" "$@" && head -c 900 "$file" > "$file.x" && mv "$file.x" "$file"');
        $this->assertFails('damaged or incomplete', fn () => $admin->backup(self::LOCAL_DB, $file, new PgBinarySet($bin, $this->binaries()->major)));
        $this->assertFileDoesNotExist($file);
    }

    public function test_a_non_superuser_cannot_stage(): void
    {
        $admin = $this->admin(login: 'app_owner');
        $this->assertFails('not a superuser', fn () => $admin->stage(self::LOCAL_DB, $this->sourceFacts(), $admin->facts(self::LOCAL_DB)));
        $this->assertLocalUntouched();
    }

    public function test_another_server_behind_the_same_address_is_refused(): void
    {
        $facts = $this->admin()->facts(self::LOCAL_DB);
        $other = $this->admin();
        $this->assertFails('not been identified', fn () => $other->stage(self::LOCAL_DB, $this->sourceFacts(), $facts));

        // Same class, same address, but the pinned identifier is another server's.
        [$admin, $staging] = $this->restored();
        (new \ReflectionProperty($admin, 'systemId'))->setValue($admin, '1234567890');
        $refusal = 'not the Postgres server seen at the start';
        $this->assertFails('not been identified', fn () => $admin->stage(self::LOCAL_DB, $this->sourceFacts(), $facts));
        $this->assertFails($refusal, fn () => $admin->restore($staging, '/nonexistent', $this->binaries()));
        $this->assertFails($refusal, fn () => $admin->checkInventory($staging, [], false));
        $this->assertFails($refusal, fn () => $admin->backup(self::LOCAL_DB, $this->workDir.'/b', $this->binaries()));
        $this->assertStringContainsString($refusal, (string) $admin->discard($staging));
        $this->assertFails('not the one seen before', fn () => $admin->facts(self::LOCAL_DB));
        $this->assertSame('1', $this->databaseExists($staging->name));
        $this->assertSame(self::CANARY, $this->localSql('SELECT note FROM public.local_canary'));
    }

    public function test_protected_names_are_refused(): void
    {
        $admin = $this->admin();
        $source = $this->sourceFacts();
        foreach (['', 'postgres', 'template0', 'template1', 'mox3sync_x', str_repeat('n', 64)] as $name) {
            $this->assertFails('Refusing to replace', fn () => $admin->stage($name, $source, $admin->facts($name)));
        }
        $this->assertFails('not about database', fn () => $admin->stage('other', $source, $admin->facts(self::LOCAL_DB)));
        $this->assertLocalUntouched();
    }

    public function test_staging_refuses_names_that_are_not_its_own(): void
    {
        foreach ([
            ['x', 'local_app', 'mox3sync_0123456789ab_old'],
            ['x', "mox3sync_0123456789ab_new\n", 'mox3sync_0123456789ab_old'],
            ['x', 'mox3sync_0123456789ab_new', 'local_app'],
            ['mox3sync_0123456789ab_new', 'mox3sync_0123456789ab_new', 'mox3sync_0123456789ab_old'],
        ] as [$live, $name, $old]) {
            $this->assertFails('Not a staging database', fn () => new Staging($live, null, $name, $old, 5, '1', []));
        }
        $this->assertFails('Not a staging database', fn () => new Staging('x', 5, 'mox3sync_0123456789ab_new', 'mox3sync_0123456789ab_old', 5, '1', []));
    }

    public function test_a_truncated_dump_leaves_the_live_database_alone(): void
    {
        $this->sourceSql('CREATE TABLE app.noise AS SELECT md5(g::text) m FROM generate_series(1, 20000) g');
        $file = $this->dump();
        file_put_contents($file, substr((string) file_get_contents($file), 0, (int) (filesize($file) * 0.6)));
        [$admin, $staging] = $this->staged();

        $this->assertFails('', fn () => $admin->restore($staging, $file, $this->binaries()));

        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_a_role_missing_locally_fails_the_restore(): void
    {
        $this->sourceSql('CREATE ROLE only_there; GRANT SELECT ON sales.orders TO only_there');
        [$admin, $staging] = $this->staged();

        $this->assertFails('role "only_there" does not exist', fn () => $admin->restore($staging, $this->dump(), $this->binaries()));

        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_a_failing_pg_restore(): void
    {
        [$admin, $staging] = $this->staged();
        $bin = $this->wrap('pg_restore', '"$real" "$@"; echo "disk full" >&2; exit 1');

        $this->assertFails('disk full', fn () => $admin->restore($staging, $this->dump(), new PgBinarySet($bin, $this->binaries()->major)));

        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_an_interrupted_restore_can_still_be_discarded(): void
    {
        [$admin, $staging] = $this->staged();
        $file = $this->dump();
        $this->runner->interrupt();

        try {
            $admin->restore($staging, $file, $this->binaries());
            $this->fail('Not interrupted.');
        } catch (Interrupted) {
        }

        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_discard_ends_sessions_in_the_staging_database(): void
    {
        [$admin, $staging] = $this->restored();
        $pdo = $this->pdo('app_ro', $staging->name);
        $pdo->beginTransaction();

        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_a_failure_after_create_leaves_no_staging_database(): void
    {
        $source = $this->sourceFacts();
        $local = $this->admin()->facts(self::LOCAL_DB);

        foreach ([
            'missing owner' => ['owner' => 'nobody_here'],
            'missing grantee' => ['acl' => [['grantee' => 'nobody_here', 'grantor' => 'app_owner', 'privilege' => 'CONNECT', 'grantable' => false]]],
            'odd privilege' => ['acl' => [['grantee' => 'app_ro', 'grantor' => 'app_owner', 'privilege' => 'CONNECT; DROP', 'grantable' => false]]],
            'bad locale' => ['collate' => 'xx_YY.nope'],
            'odd provider' => ['locale_provider' => 'z'],
        ] as $what => $change) {
            $admin = $this->admin();
            $admin->facts(self::LOCAL_DB);
            $facts = $local;
            $facts['database'] = $change + $facts['database'];
            $this->assertFails('', fn () => $admin->stage(self::LOCAL_DB, $source, $facts), $what);
            $this->assertLocalUntouched();
        }
    }

    public function test_a_create_whose_client_is_killed_is_cleaned_up(): void
    {
        $done = 'case "$sql" in *"CREATE DATABASE"*) ';
        foreach ([
            'after' => $done.'feed "$@" >/dev/null; kill -9 $$;; *) feed "$@";; esac',
            'before' => $done.'kill -9 $$;; *) feed "$@";; esac',
            'during' => $done.'feed "$@" & sleep 0.06; kill -9 $!; kill -9 $$;; *) feed "$@";; esac',
            'garbage' => $done.'feed "$@" >/dev/null; echo garbage;; *) feed "$@";; esac',
        ] as $when => $body) {
            $admin = $this->admin($this->wrap('psql', $body));
            $this->assertFails('', fn () => $admin->stage(self::LOCAL_DB, $this->sourceFacts(), $admin->facts(self::LOCAL_DB)), $when);
            usleep(300000);
            $this->assertLocalUntouched();
        }
    }

    public function test_a_live_database_replaced_before_staging_is_noticed(): void
    {
        $admin = $this->admin();
        $facts = $admin->facts(self::LOCAL_DB);
        self::$local->sql('ALTER DATABASE local_app RENAME TO elsewhere; CREATE DATABASE local_app');

        $this->assertFails('created, dropped or replaced', fn () => $admin->stage(self::LOCAL_DB, $this->sourceFacts(), $facts));
        $this->assertNoStagingDatabases();
    }

    public function test_discard_drops_only_the_database_it_made(): void
    {
        [$admin, $staging] = $this->staged();
        self::$local->sql("DROP DATABASE {$staging->name}; CREATE DATABASE {$staging->name}");
        $this->assertStringContainsString('not the database this sync made', (string) $admin->discard($staging));
        $this->assertSame('1', $this->databaseExists($staging->name));

        // The staging database has become the live one.
        [$admin, $staging] = $this->staged();
        self::$local->sql("ALTER DATABASE local_app RENAME TO elsewhere; ALTER DATABASE {$staging->name} RENAME TO local_app");
        self::$local->sql("ALTER DATABASE local_app RENAME TO {$staging->name}; CREATE DATABASE local_app");
        $twisted = new Staging($staging->live, $staging->liveOid, $staging->name, $staging->old, (int) self::$local->sql("SELECT oid FROM pg_database WHERE datname = 'local_app'"), $staging->systemId, []);
        $this->assertNotNull($admin->discard($twisted));
        $this->assertSame('1', $this->databaseExists('local_app'));
        $this->assertSame('1', $this->databaseExists($staging->name));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mismatches')]
    public function test_inventory_mismatch_is_detected(string $change, string $difference): void
    {
        [$admin, $staging, $source] = $this->restored();
        $admin->checkInventory($staging, $source['inventory'], false);

        self::$local->sql($change, $staging->name);

        $this->assertFails($difference, fn () => $admin->checkInventory($staging, $source['inventory'], false));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function mismatches(): array
    {
        return [
            'owner' => ['ALTER TABLE sales.orders OWNER TO app_rw', 'missing: table sales.orders owner app_owner'],
            'lost grant' => ['REVOKE SELECT ON sales.orders FROM app_ro', 'missing: table sales.orders grant SELECT to app_ro'],
            'extra grant' => ['GRANT SELECT ON billing.invoices TO app_ro', 'not on the source: table billing.invoices grant SELECT to app_ro'],
            'lost column grant' => ['REVOKE SELECT (email) ON app.customers FROM app_ro', 'missing: table app.customers column email grant SELECT to app_ro'],
            'policy' => ['DROP POLICY documents_read ON app.documents', 'missing: policy documents_read on app.documents'],
            'row security' => ['ALTER TABLE app.documents DISABLE ROW LEVEL SECURITY', 'missing: table app.documents row security true, forced false'],
            'forced row security' => ['ALTER TABLE app.documents FORCE ROW LEVEL SECURITY', 'not on the source: table app.documents row security true, forced true'],
            'table' => ['DROP TABLE inventory.audit', 'missing: '],
            'function' => ['DROP FUNCTION billing.count_private_notes()', 'missing: function billing.count_private_notes()'],
            'default privileges' => ['ALTER DEFAULT PRIVILEGES FOR ROLE app_owner IN SCHEMA app REVOKE SELECT ON TABLES FROM app_ro', 'missing: default acl'],
        ];
    }

    public function test_an_inventory_mismatch_lists_only_the_first_differences(): void
    {
        [$admin, $staging] = $this->staged();

        $this->assertFails("missing: 1010\nand ", fn () => $admin->checkInventory($staging, array_map(strval(...), range(1001, 1024)), false), except: 'missing: 1011');
    }

    public function test_check_login(): void
    {
        [$admin, $staging] = $this->restored();

        $admin->checkLogin($staging, $this->appLogin());
        $this->assertFails('password authentication failed', fn () => $admin->checkLogin($staging, $this->appLogin()->withCredentials('app_owner', 'wrong')));
        $other = new PgEndpoint('127.0.0.1', self::$production->port(), 'app_owner', 'x', self::SOURCE_DB);
        $this->assertFails('another server', fn () => $admin->checkLogin($staging, $other));
        self::$local->sql("REVOKE CONNECT ON DATABASE {$staging->name} FROM app_ro, app_rw, app_owner, PUBLIC");
        $this->assertFails('permission denied', fn () => $admin->checkLogin($staging, $this->appLogin('app_ro')));
    }

    public function test_settings_that_would_break_a_restore_are_applied_after_it(): void
    {
        self::$local->sql("ALTER DATABASE local_app SET default_transaction_read_only = on; ALTER DATABASE local_app SET statement_timeout = '1ms';"
            .'ALTER DATABASE local_app SET lock_timeout = 1; ALTER DATABASE local_app CONNECTION LIMIT 0');

        [$admin, $staging, $source] = $this->restored();
        $admin->checkInventory($staging, $source['inventory'], false);

        $this->assertEquals($this->databaseFacts(self::LOCAL_DB), $this->databaseFacts($staging->name));
        $this->assertFails('too many connections', fn () => $admin->checkLogin($staging, $this->appLogin()));
    }

    public function test_a_source_without_public_has_none_locally_either(): void
    {
        $this->sourceSql('DROP SCHEMA public CASCADE');
        [$admin, $staging, $source] = $this->restored();

        $admin->checkInventory($staging, $source['inventory'], false);
        $this->assertSame('0', self::$local->sql("SELECT count(*) FROM pg_namespace WHERE nspname = 'public'", $staging->name));
    }

    /** @return array{0: LocalAdmin, 1: Staging, 2: array<string, mixed>} */
    private function staged(string $live = self::LOCAL_DB, ?string $binDir = null): array
    {
        $admin = $this->admin($binDir);
        $source = $this->sourceFacts();

        return [$admin, $admin->stage($live, $source, $admin->facts($live)), $source];
    }

    /** @return array{0: LocalAdmin, 1: Staging, 2: array<string, mixed>} */
    private function restored(string $live = self::LOCAL_DB, ?string $binDir = null): array
    {
        [$admin, $staging, $source] = $this->staged($live, $binDir);
        $admin->restore($staging, $this->dump(), $this->binaries());

        return [$admin, $staging, $source];
    }

    private function admin(?string $binDir = null, ?string $login = null): LocalAdmin
    {
        $endpoint = new PgEndpoint(
            '127.0.0.1', self::$local->port(), $login ?? self::$local->superuser,
            $login === null ? self::$local->password : self::localPassword($login), 'postgres', 'disable',
        );

        return new LocalAdmin($endpoint, new PgBinaries($binDir ?? self::$local->binDir, $this->runner), $this->runner);
    }

    private function appLogin(string $role = 'app_owner'): PgEndpoint
    {
        return new PgEndpoint('127.0.0.1', self::$local->port(), $role, self::localPassword($role), self::LOCAL_DB, 'disable');
    }

    private function binaries(): PgBinarySet
    {
        return (new PgBinaries(self::$local->binDir, new PgRunner))->sets()[0];
    }

    /** @return array<string, mixed> */
    private function sourceFacts(): array
    {
        $query = fn (string $sql): mixed => PgCatalog::decode($this->sourceSql("SET search_path = pg_catalog;\n".$sql));

        return [...$query(PgCatalog::sourceFacts()), 'inventory' => $query(PgCatalog::inventory())];
    }

    /** @return array<string, mixed> database facts that a sync must keep */
    private function databaseFacts(string $name, ?PgCluster $cluster = null): array
    {
        $facts = PgCatalog::decode(($cluster ?? self::$local)->sql("SET search_path = pg_catalog;\n".PgCatalog::localFacts($name)))['database'];
        unset($facts['name'], $facts['oid']);
        foreach ($facts['acl'] ?? [] as $i => $grant) {
            $facts['acl'][$i] = json_encode($grant);
        }
        sort($facts['acl']);
        usort($facts['settings'], static fn (array $a, array $b): int => strcmp((string) $a['role'], (string) $b['role']));

        return $facts;
    }

    private function databaseExists(string $name): string
    {
        return self::$local->sql('SELECT count(*) FROM pg_database WHERE datname = '.PgCluster::quoteLiteral($name));
    }

    private function dump(): string
    {
        $file = $this->workDir.'/source_'.bin2hex(random_bytes(4)).'.dump';
        $pass = PgPassFile::create(self::SOURCE_PASSWORD);
        $source = new PgEndpoint('127.0.0.1', self::$production->port(), self::SOURCE_USER, self::SOURCE_PASSWORD, self::SOURCE_DB, 'disable');
        (new PgRunner)->run(PgCommands::dumpArgs(self::$production->binDir.'/pg_dump', false, $file), PgCommands::env($source, $pass->path(), true));

        return $file;
    }

    private function pdo(string $role, string $database = self::LOCAL_DB): \PDO
    {
        $name = addcslashes($database, "\\'");

        return new \PDO("pgsql:host=127.0.0.1;port=".self::$local->port().";dbname='{$name}';sslmode=disable", $role, self::localPassword($role));
    }

    /**
     * A bin dir where one client is a bash script. It has the real client as $real; a psql script also has its
     * input as $sql, and runs the real one with: feed "$@".
     */
    private function wrap(string $binary, string $body): string
    {
        $dir = $this->workDir.'/bin_'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        foreach (['psql', 'pg_dump', 'pg_restore'] as $name) {
            $real = self::$local->binDir.'/'.$name;
            if ($name !== $binary) {
                symlink($real, "{$dir}/{$name}");

                continue;
            }
            file_put_contents("{$dir}/{$name}", implode("\n", [
                '#!/bin/bash',
                'real='.escapeshellarg($real),
                'if [ "$1" = --version ]; then exec "$real" --version; fi',
                $name === 'psql' ? 'sql=$(cat); feed() { "$real" "$@" <<< "$sql"; }' : '',
                $body,
                '',
            ]));
            chmod("{$dir}/{$name}", 0700);
        }

        return $dir;
    }

    /** @param  callable(): mixed  $call */
    private function assertFails(string $message, callable $call, string $what = '', ?string $except = null): void
    {
        try {
            $call();
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            $this->assertStringContainsString($message, $e->getMessage(), $what);
            if ($except !== null) {
                $this->assertStringNotContainsString($except, $e->getMessage());
            }

            return;
        }
        $this->fail("No failure. {$what}");
    }
}
