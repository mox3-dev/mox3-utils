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
use Mox3\Utils\DbSync\Postgres\SwapUnknown;
use Symfony\Component\Process\Process;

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

    public function test_renaming_a_database_is_transactional(): void
    {
        self::$local->sql('BEGIN; ALTER DATABASE local_app RENAME TO other; ROLLBACK;');
        $this->assertLocalUntouched();

        self::$local->sql('CREATE DATABASE second; BEGIN; ALTER DATABASE local_app RENAME TO other; ALTER DATABASE second RENAME TO local_app; COMMIT;');
        $this->assertSame(self::CANARY, self::$local->sql('SELECT note FROM public.local_canary', 'other'));
    }

    public function test_swap_puts_the_copy_in_place_and_keeps_database_level_settings(): void
    {
        self::$local->sql('ALTER DATABASE local_app CONNECTION LIMIT 17; GRANT CREATE ON DATABASE local_app TO app_rw WITH GRANT OPTION;'
            ."ALTER DATABASE local_app SET \"app.tenant\" = 'it''s \\ x'; ALTER DATABASE local_app SET DateStyle = 'German, DMY';"
            ."ALTER ROLE app_rw IN DATABASE local_app SET search_path = sales, \"Mixed Case\", \"a,b\";"
            ."ALTER DATABASE local_app SET session_preload_libraries = plpgsql, \"plpgsql\"");
        $before = $this->databaseFacts(self::LOCAL_DB);

        $staging = $this->synced();

        $this->assertNoStagingDatabases();
        $this->assertEquals($before, $this->databaseFacts(self::LOCAL_DB));
        $this->assertSame('app_owner', $before['owner']);
        $this->assertSame((string) $staging->oid, self::$local->sql("SELECT oid FROM pg_database WHERE datname = 'local_app'"));
        $this->assertSame('app, "Mixed Case", public', $this->localSql('SHOW search_path', 'app_owner'));
        $this->assertSame('sales, "Mixed Case", "a,b"', $this->localSql('SHOW search_path', 'app_rw'));
        $this->assertSame('45s', $this->localSql('SHOW statement_timeout', 'app_owner'));
        $this->assertSame('5MB', $this->localSql('SHOW work_mem', 'app_ro'));
        $this->assertSame("it's \\ x", $this->localSql('SHOW app.tenant', 'app_ro'));
        $this->assertSame('3', $this->localSql('SELECT count(*) FROM "Order Items", migrations WHERE "Id" = 1', 'app_owner'));
        $this->assertFails('does not exist', fn () => $this->localSql('SELECT * FROM public.local_canary'));
    }

    public function test_a_first_run_takes_database_level_settings_from_the_source(): void
    {
        self::$local->sql('DROP DATABASE local_app');
        self::$production->sql('ALTER DATABASE source_app CONNECTION LIMIT 23');

        $this->synced();

        $keep = static fn (array $facts): array => array_intersect_key($facts, array_flip(['owner', 'acl', 'settings', 'connection_limit', 'encoding']));
        $this->assertEquals($keep($this->databaseFacts(self::SOURCE_DB, self::$production)), $keep($this->databaseFacts(self::LOCAL_DB)));
        $this->assertSame('app, sales, "Mixed Case", public', $this->localSql('SHOW search_path', 'app_owner'));
        $this->assertSame('sales, app, public', $this->localSql('SHOW search_path', 'app_rw'));
        $this->assertNoStagingDatabases();
    }

    public function test_a_database_that_appears_during_a_first_run_is_kept(): void
    {
        self::$local->sql('DROP DATABASE local_app');
        [$admin, $staging] = $this->restored();
        self::$local->sql('CREATE DATABASE local_app');
        self::$local->sql('CREATE TABLE precious ()', self::LOCAL_DB);

        $this->assertFails('created, dropped or replaced', fn () => $admin->swap($staging));

        $this->assertNull($admin->dropOld($staging));
        $this->assertNull($admin->discard($staging));
        $this->assertNoStagingDatabases();
        $this->assertSame('0', $this->localSql('SELECT count(*) FROM precious'));
    }

    public function test_the_locale_of_the_local_database_is_kept(): void
    {
        $major = $this->binaries()->major;
        $locales = ["LOCALE_PROVIDER libc LC_COLLATE 'C' LC_CTYPE 'POSIX'"];
        if ($major >= 17) {
            $locales[] = "LOCALE_PROVIDER builtin BUILTIN_LOCALE 'C.UTF-8' LOCALE 'C'";
        }
        if ($major >= 16 && self::$local->sql("SELECT count(*) FROM pg_collation WHERE collprovider = 'i'") !== '0') {
            $locales[] = "LOCALE_PROVIDER icu ICU_LOCALE 'de' ICU_RULES '&a < g' LOCALE 'C'";
        }

        foreach ($locales as $locale) {
            self::$local->sql("DROP DATABASE local_app; CREATE DATABASE local_app OWNER app_owner TEMPLATE template0 ENCODING 'UTF8' {$locale}");
            $before = PgCatalog::decode(self::$local->sql("SET search_path = pg_catalog;\n".PgCatalog::localFacts(self::LOCAL_DB)))['database'];
            $this->synced();
            $after = PgCatalog::decode(self::$local->sql("SET search_path = pg_catalog;\n".PgCatalog::localFacts(self::LOCAL_DB)))['database'];
            unset($before['oid'], $after['oid']);
            $this->assertSame($before, $after);
        }
    }

    public function test_a_hostile_database_name(): void
    {
        $name = "we\"ird 'db' \$mox3\$ \\ :x :'y' = {\$z} %I; --";
        $ident = PgCatalog::ident($name);
        self::$local->sql("ALTER DATABASE local_app RENAME TO {$ident}; ALTER DATABASE {$ident} OWNER TO app_rw");
        $admin = $this->admin();
        $admin->facts($name);
        $file = DumpFile::create($this->workDir, $name);
        $admin->backup($name, $file, $this->binaries());
        $this->assertGreaterThan(0, filesize($file));

        $this->synced($name);

        $this->assertSame('400', self::$local->sql('SELECT count(*) FROM sales.orders', $name));
        $this->assertSame('app_rw', $this->databaseFacts($name)['owner']);
        $this->assertNoStagingDatabases();
        $this->assertSame("postgres\n{$name}", self::$local->sql('SELECT datname FROM pg_database WHERE NOT datistemplate ORDER BY 1'));
    }

    public function test_open_connections_are_ended_by_the_swap(): void
    {
        [$admin, $staging] = $this->restored();
        $idle = $this->pdo('app_owner');
        $idle->beginTransaction();
        $idle->exec('LOCK TABLE sales.orders');
        $other = $this->pdo('app_ro', $staging->name);

        $start = microtime(true);
        $admin->swap($staging);

        $this->assertLessThan(5, microtime(true) - $start);
        $this->assertNull($admin->dropOld($staging));
        foreach ([$idle, $other] as $pdo) {
            try {
                $pdo->query('SELECT 1');
                $this->fail('Still connected.');
            } catch (\PDOException) {
            }
        }
        $this->assertSame('400', $this->localSql('SELECT count(*) FROM sales.orders'));
        $this->assertNoStagingDatabases();
    }

    public function test_clients_that_reconnect_in_a_loop(): void
    {
        [$admin, $staging] = $this->restored();
        $code = '$end = microtime(true) + 60; while (microtime(true) < $end) { try { $p = new PDO($argv[1], "app_ro", $argv[2]); '
            .'while (true) { $p->query("SELECT 1")->fetchAll(); echo "."; usleep(1000); } } catch (PDOException) {} }';
        $dsn = 'pgsql:host=127.0.0.1;port='.self::$local->port().';dbname=local_app;sslmode=disable';
        $clients = [];
        try {
            for ($i = 0; $i < 4; $i++) {
                $clients[] = $client = new Process([PHP_BINARY, '-r', $code, $dsn, self::localPassword('app_ro')], null, null, null, 120);
                $client->start();
            }
            foreach ($clients as $client) {
                $client->waitUntil(static fn (): bool => true);
            }

            $admin->swap($staging);
            $this->assertNull($admin->dropOld($staging));

            $this->assertSame('400', $this->localSql('SELECT count(*) FROM sales.orders'));
            $this->assertNoStagingDatabases();
            foreach ($clients as $client) {
                $client->clearOutput();
                $client->waitUntil(static fn (): bool => true);
                $this->assertTrue($client->isRunning());
            }
        } finally {
            foreach ($clients as $client) {
                $client->stop(0);
            }
        }
    }

    /** A frozen session in the copy makes the second of the two renames fail, every time. */
    public function test_a_session_that_does_not_end_stops_the_swap(): void
    {
        [$admin, $staging] = $this->restored();
        $stuck = $this->pdo('app_ro', $staging->name);
        $pid = (int) $stuck->query('SELECT pg_backend_pid()')->fetchColumn();

        $this->frozen($pid, function () use ($admin, $staging, $pid): void {
            $this->assertFails("pid {$pid} (app_ro", fn () => $admin->swap($staging));
        });

        $this->assertSame(self::CANARY, $this->localSql('SELECT note FROM public.local_canary'));
        $this->assertSame('0', $this->databaseExists($staging->old));
        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_a_client_killed_between_the_two_renames_changes_nothing(): void
    {
        $bin = $this->wrapSwap('"$real" "$@" <<< "$sql" & sleep 1.5; kill -9 $!; kill -9 $$');
        [$admin, $staging] = $this->restored(binDir: $bin);
        $stuck = $this->pdo('app_ro', $staging->name);

        $this->frozen((int) $stuck->query('SELECT pg_backend_pid()')->fetchColumn(), function () use ($admin, $staging): void {
            $this->assertFails('nothing was changed', fn () => $admin->swap($staging));
            $this->assertSame('0', self::$local->sql("SELECT count(*) FROM pg_stat_activity WHERE application_name = '{$staging->tag()}'"));
        });

        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_a_client_killed_before_the_swap_changes_nothing(): void
    {
        [$admin, $staging] = $this->restored(binDir: $this->wrapSwap('kill -9 $$'));

        $this->assertFails('nothing was changed', fn () => $admin->swap($staging));

        $this->assertStringContainsString('may be left', (string) $admin->dropOld($staging));
        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_a_client_that_fails_after_the_commit_still_swapped(): void
    {
        [$admin, $staging] = $this->restored(binDir: $this->wrapSwap('feed "$@"; kill -9 $$'));

        $admin->swap($staging);

        $this->assertStringContainsString('it is the live database', (string) $admin->discard($staging));
        $this->assertNull($admin->dropOld($staging));
        $this->assertSame('400', $this->localSql('SELECT count(*) FROM sales.orders'));
        $this->assertNoStagingDatabases();
    }

    public function test_the_sync_killed_during_the_swap_leaves_both_databases_whole(): void
    {
        [$admin, $staging] = $this->restored(binDir: $this->wrapSwap('kill -9 $PPID; feed "$@"'));

        $passFiles = glob(sys_get_temp_dir().'/mox3pg_*') ?: [];
        $child = pcntl_fork();
        if ($child === 0) {
            try {
                $admin->swap($staging);
            } finally {
                posix_kill(getmypid(), SIGKILL); // no shutdown functions: they belong to the parent
            }
        }
        pcntl_waitpid($child, $status);
        $this->assertTrue(pcntl_wifsignaled($status));

        for ($i = 0; $i < 40 && $this->databaseExists($staging->old) === '0'; $i++) {
            usleep(100000);
        }
        // A SIGKILL leaves the password file behind; here it holds the test cluster's password.
        foreach (array_diff(glob(sys_get_temp_dir().'/mox3pg_*') ?: [], $passFiles) as $file) {
            if (is_file($file) && str_contains((string) file_get_contents($file), PgPassFile::render(self::$local->password))) {
                unlink($file);
            }
        }
        $this->assertSame('400', $this->localSql('SELECT count(*) FROM sales.orders'));
        $this->assertSame(self::CANARY, self::$local->sql('SELECT note FROM public.local_canary', $staging->old));
    }

    public function test_nothing_is_dropped_when_the_outcome_cannot_be_read(): void
    {
        $flag = $this->workDir.'/down';
        foreach (['feed "$@"; ', ''] as $swap) {
            @unlink($flag);
            $bin = $this->wrap('psql', "if [ -e '{$flag}' ]; then echo 'server down' >&2; exit 2; fi; case \"\$sql\" in *'RENAME TO'*) {$swap}touch '{$flag}'; exit 2;; *) feed \"\$@\";; esac");
            [$admin, $staging] = $this->restored(binDir: $bin);
            $databases = self::$local->sql('SELECT count(*) FROM pg_database');

            try {
                $admin->swap($staging);
                $this->fail('No failure.');
            } catch (SwapUnknown $e) {
                $this->assertStringContainsString($staging->old, $e->getMessage());
                $this->assertStringContainsString('server down', $e->getMessage());
            }

            unlink($flag); // the server is back, and still nothing may go
            $this->assertStringContainsString('was kept', (string) $admin->discard($staging));
            $this->assertStringContainsString('was kept', (string) $admin->dropOld($staging));
            $this->assertSame($databases, self::$local->sql('SELECT count(*) FROM pg_database'));
        }
    }

    public function test_a_live_database_replaced_by_someone_else_is_not_swapped(): void
    {
        [$admin, $staging] = $this->restored();
        self::$local->sql('ALTER DATABASE local_app RENAME TO elsewhere; CREATE DATABASE local_app');
        self::$local->sql('CREATE TABLE precious ()', self::LOCAL_DB);

        $this->assertFails('created, dropped or replaced', fn () => $admin->swap($staging));

        $this->assertStringContainsString('created, dropped or replaced', (string) $admin->dropOld($staging));
        $this->assertNull($admin->discard($staging));
        $this->assertNoStagingDatabases();
        $this->assertSame('0', $this->localSql('SELECT count(*) FROM precious'));
        $this->assertSame(self::CANARY, self::$local->sql('SELECT note FROM public.local_canary', 'elsewhere'));
    }

    /** The same, but too late for the check at the start: the rename itself has to notice. */
    public function test_a_live_database_replaced_after_the_check_is_not_swapped(): void
    {
        $bin = $this->wrapSwap('sql="${sql/PERFORM pg_terminate_backend/PERFORM pg_sleep(2); PERFORM pg_terminate_backend}"; feed "$@"');
        [$admin, $staging] = $this->restored(binDir: $bin);
        $file = $this->workDir.'/replace.php';
        file_put_contents($file, '<?php usleep(1000000); $p = new PDO($argv[1], $argv[2], $argv[3]); $p->exec("ALTER DATABASE local_app RENAME TO elsewhere"); $p->exec("CREATE DATABASE local_app");');
        $other = new Process([PHP_BINARY, $file, 'pgsql:host=127.0.0.1;port='.self::$local->port().';dbname=postgres;sslmode=disable', self::$local->superuser, self::$local->password]);
        $other->start();

        $this->assertFails('changed during the swap', fn () => $admin->swap($staging));
        $other->wait();

        $this->assertSame('1', $this->databaseExists('local_app'));
        $this->assertSame(self::CANARY, self::$local->sql('SELECT note FROM public.local_canary', 'elsewhere'));
        $this->assertNull($admin->discard($staging));
        $this->assertNoStagingDatabases();
    }

    public function test_the_wrong_server_is_neither_swapped_nor_dropped(): void
    {
        [$admin, $staging] = $this->restored();
        $id = new \ReflectionProperty($admin, 'systemId');
        $real = $id->getValue($admin);
        $id->setValue($admin, '1234567890');

        try {
            $admin->swap($staging);
            $this->fail('Swapped.');
        } catch (SwapUnknown $e) {
            $this->assertStringContainsString('not the Postgres server seen at the start', $e->getMessage());
        }
        $id->setValue($admin, $real);
        $this->assertSame(self::CANARY, $this->localSql('SELECT note FROM public.local_canary'));
        $this->assertSame('1', $this->databaseExists($staging->name));

        $admin = $this->admin();
        $admin->facts(self::LOCAL_DB);
        $admin->swap($staging);
        $id->setValue($admin, '1234567890');
        $this->assertStringContainsString('not the Postgres server', (string) $admin->dropOld($staging));
        $this->assertSame('1', $this->databaseExists($staging->old));
    }

    public function test_drop_old_drops_only_the_database_that_was_live(): void
    {
        [$admin, $staging] = $this->restored();
        $this->assertStringContainsString('may be left', (string) $admin->dropOld($staging));
        $this->assertSame(self::CANARY, $this->localSql('SELECT note FROM public.local_canary'));

        $admin->swap($staging);
        self::$local->sql("ALTER DATABASE {$staging->old} RENAME TO saved; CREATE DATABASE {$staging->old}");
        $this->assertStringContainsString($staging->old, (string) $admin->dropOld($staging));
        $this->assertSame('1', $this->databaseExists($staging->old));

        self::$local->sql("DROP DATABASE {$staging->old}; ALTER DATABASE saved RENAME TO {$staging->old}");
        self::$local->sql("BEGIN; CREATE TABLE blocker (); PREPARE TRANSACTION 'blocker'", $staging->old);
        $warning = (string) $admin->dropOld($staging);
        $this->assertStringContainsString("Database {$staging->old} may be left", $warning);
        $this->assertStringContainsString('prepared transaction', $warning);
    }

    public function test_an_interrupted_sync_still_finishes_the_swap(): void
    {
        [$admin, $staging] = $this->restored();
        $this->runner->interrupt();

        $admin->swap($staging);

        $this->assertNull($admin->dropOld($staging));
        $this->assertSame('400', $this->localSql('SELECT count(*) FROM sales.orders'));
        $this->assertNoStagingDatabases();
    }

    public function test_row_level_security_foreign_keys_and_materialized_views_survive(): void
    {
        $this->sourceSql(<<<'SQL'
            SET ROLE app_owner;
            CREATE TABLE app.tenants (id int PRIMARY KEY, name text);
            CREATE TABLE app.tenant_rows (id int PRIMARY KEY, tenant_id int NOT NULL REFERENCES app.tenants (id));
            INSERT INTO app.tenants VALUES (1, 'a'), (2, 'b');
            INSERT INTO app.tenant_rows VALUES (1, 1), (2, 2), (3, 2);
            CREATE TABLE app.plain (id int PRIMARY KEY, row_id int REFERENCES app.tenant_rows (id));
            INSERT INTO app.plain VALUES (1, 3);
            ALTER TABLE app.tenants ENABLE ROW LEVEL SECURITY;
            ALTER TABLE app.tenants FORCE ROW LEVEL SECURITY;
            ALTER TABLE app.tenant_rows ENABLE ROW LEVEL SECURITY;
            ALTER TABLE app.tenant_rows FORCE ROW LEVEL SECURITY;
            CREATE POLICY own ON app.tenants USING (id = current_setting('app.tenant', true)::int);
            CREATE POLICY own ON app.tenant_rows AS RESTRICTIVE FOR SELECT TO app_ro USING (tenant_id = 2);
            CREATE MATERIALIZED VIEW reporting.titles AS SELECT title FROM app.documents;
            SQL);

        $this->synced();

        $rows = 'SELECT (SELECT count(*) FROM app.tenants), (SELECT count(*) FROM app.tenant_rows), (SELECT count(*) FROM app.plain), (SELECT count(*) FROM reporting.titles)';
        $this->assertSame('2|3|1|4', $this->localSql($rows));
        foreach ([
            'SELECT oid::regclass, relrowsecurity, relforcerowsecurity FROM pg_class WHERE relkind = \'r\' AND oid >= 16384 ORDER BY oid::regclass::text COLLATE "C"',
            'SELECT schemaname, tablename, policyname, permissive, roles, cmd, qual, with_check FROM pg_policies ORDER BY 1, 2, 3',
            "SELECT conrelid::regclass, conname, convalidated, pg_get_constraintdef(oid) FROM pg_constraint WHERE contype = 'f' ORDER BY 1::text COLLATE \"C\", 2",
        ] as $sql) {
            $sql = "SET search_path = pg_catalog; {$sql}";
            $this->assertNotSame('', $this->sourceSql($sql));
            $this->assertSame($this->sourceSql($sql), $this->localSql($sql));
        }
        $this->assertSame('1', $this->localSql("SET app.tenant = 1; SELECT count(*) FROM app.tenants", 'app_owner'));
    }

    /** pg_restore turns row_security off, so refreshing such a view is an error. Nothing is lost by it. */
    public function test_a_materialized_view_whose_owner_row_level_security_restricts_fails_the_restore(): void
    {
        $this->sourceSql('SET ROLE app_owner; CREATE MATERIALIZED VIEW reporting.titles AS SELECT title FROM app.documents; ALTER TABLE app.documents FORCE ROW LEVEL SECURITY');
        [$admin, $staging] = $this->staged();

        $this->assertFails('row-level security', fn () => $admin->restore($staging, $this->dump(), $this->binaries()));

        $this->assertNull($admin->discard($staging));
        $this->assertLocalUntouched();
    }

    public function test_every_role_can_do_exactly_what_it_can_on_the_source(): void
    {
        $this->synced();

        $matrix = <<<'SQL'
            SET search_path = pg_catalog;
            WITH r AS (SELECT unnest(ARRAY['app_owner', 'app_rw', 'app_ro']) r),
            n AS (SELECT * FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'),
            c AS (SELECT c.* FROM pg_class c JOIN n ON n.oid = c.relnamespace),
            p AS (
                SELECT r, 'schema ' || nspname o, v, has_schema_privilege(r, n.oid, v) ok FROM r, n, unnest(ARRAY['USAGE', 'CREATE', 'USAGE WITH GRANT OPTION']) v
                UNION ALL SELECT r, c.oid::regclass::text, v, has_table_privilege(r, c.oid, v) FROM r, c,
                    unnest(ARRAY['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER', 'SELECT WITH GRANT OPTION']) v WHERE relkind IN ('r', 'p', 'v', 'm', 'f')
                UNION ALL SELECT r, c.oid::regclass || '.' || attname, v, has_column_privilege(r, c.oid, attnum, v) FROM r, c JOIN pg_attribute a ON attrelid = c.oid AND attnum > 0 AND NOT attisdropped,
                    unnest(ARRAY['SELECT', 'INSERT', 'UPDATE', 'REFERENCES']) v WHERE relkind IN ('r', 'p', 'v', 'm', 'f')
                UNION ALL SELECT r, c.oid::regclass::text, v, CASE WHEN relkind = 'S' THEN has_sequence_privilege(r, c.oid, v) END FROM r, c, unnest(ARRAY['USAGE', 'SELECT', 'UPDATE']) v WHERE relkind = 'S'
                UNION ALL SELECT r, f.oid::regprocedure::text, 'EXECUTE', has_function_privilege(r, f.oid, 'EXECUTE') FROM r, pg_proc f JOIN n ON n.oid = pronamespace
                UNION ALL SELECT r, 'type ' || format_type(t.oid, NULL), 'USAGE', has_type_privilege(r, t.oid, 'USAGE') FROM r, pg_type t JOIN n ON n.oid = typnamespace
                UNION ALL SELECT r.r, 'member of ' || x.r, 'USAGE', pg_has_role(r.r, x.r, 'USAGE') FROM r, r x
            )
            SELECT r, o, v, ok FROM p ORDER BY r COLLATE "C", o COLLATE "C", v COLLATE "C"
            SQL;
        $expected = $this->sourceSql($matrix);
        $this->assertSame($expected, $this->localSql($matrix));
        $this->assertGreaterThan(500, substr_count($expected, "\n"));
        $this->assertStringContainsString('|t', $expected);
        $this->assertStringContainsString('|f', $expected);

        // For real, with the roles' own logins.
        $denied = $allowed = 0;
        foreach (self::APP_ROLES as $role) {
            foreach ([
                'SELECT count(*), sum(total) FROM sales.orders',
                'SELECT id, name, email FROM app.customers ORDER BY id',
                'SELECT md5(string_agg(avatar::text || tax_number, \',\' ORDER BY id)) FROM app.customers',
                'SELECT title FROM app.documents ORDER BY id',
                'SELECT note FROM billing.private_notes ORDER BY id',
                'SELECT billing.count_private_notes()',
                'SELECT owner_name FROM sales.leads ORDER BY id',
                'SELECT count(*) FROM reporting.daily_totals',
                'SELECT sum(total) FROM reporting.order_list',
                'SELECT count(*) FROM billing.invoices',
                'SELECT migration FROM public.migrations ORDER BY id',
                "INSERT INTO app.documents (customer_id, title) VALUES (1, 'x') RETURNING id",
                "INSERT INTO app.documents (customer_id, title, published) VALUES (1, 'x', true)",
                "INSERT INTO sales.orders (customer_id, total, placed_on) VALUES (1, 1, '2026-01-01') RETURNING id",
                "INSERT INTO sales.orders (customer_id, total, placed_on) VALUES (99, 1, '2026-01-01')",
                'UPDATE inventory.products SET stock = 1 RETURNING sku',
                'UPDATE billing.invoices SET amount = 1',
                'UPDATE billing.invoices SET order_id = 1',
                'DELETE FROM app.customers WHERE id = 3 RETURNING id',
                "SELECT nextval('billing.invoice_numbers')",
                'CREATE TABLE app.made_here (id int)',
                'DROP TABLE inventory.audit',
                'ALTER TABLE app.documents DISABLE ROW LEVEL SECURITY',
            ] as $sql) {
                $run = static function (PgCluster $cluster, string $db, string $password) use ($sql, $role): string {
                    try {
                        return 'ok: '.$cluster->sql("BEGIN;\n{$sql};\nROLLBACK;", $db, $role, $password);
                    } catch (\RuntimeException $e) {
                        return 'error: '.substr($e->getMessage(), (int) strpos($e->getMessage(), 'ERROR:'));
                    }
                };
                $there = $run(self::$production, self::SOURCE_DB, self::productionPassword($role));
                $this->assertSame($there, $run(self::$local, self::LOCAL_DB, self::localPassword($role)), "{$role}: {$sql}");
                str_starts_with($there, 'ok') ? $allowed++ : $denied++;
            }
        }
        $this->assertGreaterThan(20, $allowed);
        $this->assertGreaterThan(15, $denied);
    }

    /** The whole sequence, as a sync runs it. */
    private function synced(string $live = self::LOCAL_DB): Staging
    {
        [$admin, $staging, $source] = $this->restored($live);
        $admin->checkInventory($staging, $source['inventory'], false);
        $admin->checkLogin($staging, $this->appLogin());
        $admin->swap($staging);
        $this->assertNull($admin->dropOld($staging));

        return $staging;
    }

    /** A psql that behaves oddly on the swap only. */
    private function wrapSwap(string $body): string
    {
        return $this->wrap('psql', "case \"\$sql\" in *'RENAME TO'*) {$body};; *) feed \"\$@\";; esac");
    }

    /** Run something while a server process of the local test cluster is stopped and cannot react to anything. */
    private function frozen(int $pid, callable $call): void
    {
        $this->assertSame((string) self::$local->pid(), trim((string) shell_exec('ps -o ppid= -p '.$pid)));
        posix_kill($pid, SIGSTOP);
        try {
            $call();
        } finally {
            posix_kill($pid, SIGCONT);
        }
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
