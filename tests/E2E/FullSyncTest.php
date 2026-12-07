<?php

namespace Mox3\Utils\Tests\E2E;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Mox3\Utils\DbSync\Postgres\PgCommands;
use Mox3\Utils\DbSync\Postgres\PgEndpoint;
use Mox3\Utils\DbSync\Postgres\PgPassFile;
use Mox3\Utils\DbSync\Postgres\PgRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/** The whole command, against real servers. */
class FullSyncTest extends E2ETestCase
{
    private const PLAIN = 'plain_login';

    private const PLAIN_PASSWORD = 'plain-login-password';

    /** Local port of the tunnel, when the mode has one. */
    private ?int $tunnelPort = null;

    /** @var list<string> */
    private array $passFilesBefore = [];

    private ?Process $forwarder = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->passFilesBefore = self::passFiles();
    }

    protected function tearDown(): void
    {
        $this->forwarder?->stop();
        $this->forwarder = null;

        try {
            $this->assertNothingOpen();
        } finally {
            parent::tearDown();
        }
    }

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['direct' => ['direct'], 'tunnel' => ['tunnel'], 'ssh' => ['ssh']];
    }

    #[DataProvider('modes')]
    public function test_a_full_import(string $mode): void
    {
        [$bin, $psLog] = $this->makePsWrappers();
        $sshLog = $this->mode($mode, $bin);
        $this->postgresConfig(['bin_dir' => $bin]);
        $this->assertSame('app_owner', DB::scalar('SELECT current_user')); // an open connection to the old database

        [$exit, $output] = $this->sync();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("Import complete into 'local_app'", $output);
        $this->assertMatchesRegularExpression('/Destination .*local_app @ .*\(replaced\)/', $output);
        $this->assertSame('400', (string) DB::select('SELECT count(*) AS n FROM sales.orders')[0]->n);
        $this->assertSame('app_owner', DB::scalar('SELECT current_user'));
        $this->assertFullCopy();
        $this->assertSame([], $this->exports());

        $secrets = [self::SOURCE_PASSWORD, self::LOCAL_ADMIN_PASSWORD, self::localPassword('app_owner')];
        $this->assertPsLogClean($psLog, $secrets);
        $this->assertFileHasNoSecrets($sshLog, $secrets);
        $this->assertNoSecrets($output);
        $this->assertSame($mode === 'direct', filesize($sshLog) === 0);
    }

    /** The likely production setup: over ssh, production has the local database's host, port and name. */
    #[DataProvider('modesWithOneName')]
    public function test_source_and_target_with_the_same_name(string $mode): void
    {
        self::$local->sql('ALTER DATABASE local_app RENAME TO '.self::SOURCE_DB);
        config(['database.connections.local.database' => self::SOURCE_DB]);
        $this->mode($mode, $this->remoteClientsOnPort(self::$production->port()));
        if ($mode === 'ssh') {
            config(['database.connections.production.port' => self::$local->port()]);
        }
        $this->assertSame('127.0.0.1', config('database.connections.production.host'));

        [$exit, $output] = $this->sync();

        $this->assertSame(0, $exit, $output);
        $this->assertFullCopy(self::SOURCE_DB);
    }

    /** @return array<string, array{0: string}> */
    public static function modesWithOneName(): array
    {
        return ['ssh' => ['ssh'], 'tunnel' => ['tunnel'], 'direct, by port' => ['direct']];
    }

    public function test_row_level_security_survives_with_every_row(): void
    {
        $this->sourceSql('ALTER TABLE app.documents FORCE ROW LEVEL SECURITY');

        $this->assertSyncs();

        $this->assertSame('4', $this->localSql('SELECT count(*) FROM app.documents'));
        $this->assertSame('t|t', $this->localSql("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = 'app.documents'::regclass"));
        $policies = 'SELECT schemaname, tablename, policyname, permissive, roles, cmd, qual, with_check FROM pg_policies ORDER BY 1, 2, 3';
        $this->assertSame($this->sourceSql($policies), $this->localSql($policies));
    }

    public function test_sequences_continue(): void
    {
        $this->assertSyncs();

        foreach (["nextval('billing.invoice_numbers')", "nextval('app.customers_id_seq')", "nextval(pg_get_serial_sequence('sales.orders', 'id'))"] as $next) {
            $this->assertSame($this->sourceSql("SELECT {$next}"), $this->localSql("SELECT {$next}"));
        }
    }

    public function test_running_it_twice(): void
    {
        $this->assertSyncs();
        $this->localSql('CREATE TABLE public.local_work ()');
        $this->assertSyncs();

        $this->assertFullCopy();
        $this->assertSame('0', $this->localSql("SELECT count(*) FROM pg_class WHERE relname = 'local_work'"));
    }

    #[DataProvider('modes')]
    public function test_dump_only(string $mode): void
    {
        $this->mode($mode);
        config(['database.connections.local.port' => 1]); // not needed

        [$exit, $output] = $this->sync(['--dump-only' => true]);

        $this->assertSame(0, $exit, $output);
        $file = $this->onlyExport();
        $this->assertStringContainsString("Dump kept at: {$file}", $output);
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(400, $this->restoredCount($file, 'sales.orders'));
        $this->assertLocalUntouched();
    }

    public function test_dump_only_data_only(): void
    {
        $this->mode('ssh');

        [$exit, $output] = $this->sync(['--dump-only' => true, '--data-only' => true]);

        $this->assertSame(0, $exit, $output);
        $list = $this->restoreList($this->onlyExport());
        $this->assertStringContainsString('TABLE DATA sales orders', $list);
        $this->assertDoesNotMatchRegularExpression('/^\d+; \d+ \d+ (SCHEMA|TABLE (?!DATA)|FUNCTION|ACL|POLICY) /m', $list);
        $this->assertLocalUntouched();
    }

    public function test_keep_dump(): void
    {
        [$exit, $output] = $this->sync(['--keep-dump' => true]);

        $this->assertSame(0, $exit, $output);
        $file = $this->onlyExport();
        $this->assertStringContainsString("Dump kept at: {$file}", $output);
        $this->assertSame(3, $this->restoredCount($file, 'app.customers'));
    }

    public function test_backup(): void
    {
        [$exit, $output] = $this->sync(['--backup' => true]);

        $this->assertSame(0, $exit, $output);
        $file = $this->onlyExport();
        $this->assertStringContainsString('/local_app_backup_', $file);
        $this->assertStringContainsString("Backup kept at: {$file}", $output);
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertFullCopy();

        $this->assertSame(1, $this->restoredCount($file, 'sales.orders'));
        $this->assertSame(self::CANARY, self::$local->sql('SELECT note FROM public.local_canary', 'restored'));
    }

    public function test_a_backup_stays_when_the_restore_fails(): void
    {
        $this->postgresConfig(['bin_dir' => $this->wrapRestore('echo "disk full" >&2; exit 1')]);

        $this->assertRefused('disk full', ['--backup' => true], exports: 1);

        $this->assertStringContainsString('_backup_', $this->onlyExport());
    }

    public function test_a_failing_backup(): void
    {
        $bin = $this->wrap('pg_dump', 'if [ "$PGDATABASE" = local_app ]; then echo "backup broken" >&2; exit 1; fi; exec "$real" "$@"');
        $this->postgresConfig(['bin_dir' => $bin]);

        $this->assertRefused('backup broken', ['--backup' => true]);
    }

    #[DataProvider('modes')]
    public function test_declining_the_prompt(string $mode): void
    {
        $this->mode($mode);
        $this->artisan('db:sync-production', ['--backup' => true])
            ->expectsConfirmation("This ERASES the target database 'local_app' and replaces it. Proceed?", 'no')
            ->expectsOutputToContain('Cancelled')
            ->assertExitCode(0);

        $this->assertLocalUntouched();
        $this->assertSame([], $this->exports());
    }

    #[DataProvider('modes')]
    public function test_accepting_the_prompt(string $mode): void
    {
        $this->mode($mode);
        $this->artisan('db:sync-production')
            ->expectsConfirmation("This ERASES the target database 'local_app' and replaces it. Proceed?", 'yes')
            ->assertExitCode(0);

        $this->assertSameDataAsSource();
    }

    public function test_without_an_answer_nothing_happens(): void
    {
        [$exit] = $this->sync(['--force' => false, '--no-interaction' => true]);

        $this->assertSame(0, $exit);
        $this->assertLocalUntouched();
    }

    public function test_no_local_database_yet(): void
    {
        self::$local->sql('DROP DATABASE local_app');

        [$exit, $output] = $this->sync(['--backup' => true]);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("there is no local database 'local_app' yet", $output);
        $this->assertStringContainsString('(created)', $output);
        $this->assertSame([], $this->exports());
        $this->assertFullCopy();
        $this->assertSame('sales, app, public', $this->localSql('SHOW search_path', 'app_rw'));
    }

    /** What a published config from an older version looks like. */
    #[DataProvider('partialConfigs')]
    public function test_the_admin_defaults_to_the_app_login(mixed $postgres): void
    {
        // Without bin_dir the clients come from PATH.
        $this->setEnv('PATH', self::$local->binDir.':'.getenv('PATH'));
        config(['mox3-utils.postgres' => $postgres]);
        self::$local->sql('ALTER ROLE app_owner SUPERUSER');

        $this->assertSyncs();

        $this->assertSameDataAsSource();
    }

    /** @return array<string, array{0: mixed}> */
    public static function partialConfigs(): array
    {
        return ['missing' => [null], 'empty' => [[]], 'blank' => [['admin_username' => '', 'admin_password' => 'ignored', 'maintenance_database' => '']]];
    }

    public function test_an_app_login_that_is_no_superuser_cannot_be_the_admin(): void
    {
        $this->postgresConfig(['admin_username' => null, 'admin_password' => null]);

        $this->assertRefused('The local admin login [app_owner] is not a superuser');
    }

    public function test_an_admin_without_a_password_does_not_get_the_app_password(): void
    {
        self::$local->sql('CREATE ROLE other_admin SUPERUSER LOGIN PASSWORD '.PgCluster::quoteLiteral(self::localPassword('app_owner')));
        config(['mox3-utils.postgres' => ['admin_username' => 'other_admin', 'bin_dir' => self::$local->binDir]]);

        $this->assertRefused('no password supplied');
    }

    public function test_an_app_login_separate_from_the_admin(): void
    {
        config(['database.connections.local.username' => 'app_ro', 'database.connections.local.password' => self::localPassword('app_ro')]);

        $this->assertSyncs();

        $this->assertSame('app_ro', DB::scalar('SELECT current_user'));
        $this->assertSame(400, DB::table('sales.orders')->count());
    }

    public function test_an_app_login_that_does_not_work_stops_before_the_swap(): void
    {
        config(['database.connections.local.password' => 'wrong-app-password']);

        $output = $this->assertRefused('cannot connect to the restored copy');

        $this->assertStringNotContainsString('wrong-app-password', $output);
    }

    public function test_a_source_login_that_does_not_work(): void
    {
        config(['database.connections.production.password' => 'wrong-source-password']);

        $output = $this->assertRefused('password authentication failed');

        $this->assertStringNotContainsString('wrong-source-password', $output);
    }

    public function test_row_level_security_that_hides_rows_is_refused(): void
    {
        $this->usePlainSourceLogin('GRANT pg_read_all_data TO '.self::PLAIN);

        foreach ([[], ['--dump-only' => true]] as $options) {
            $output = $this->assertRefused('app.documents, billing.private_notes', $options);
            $this->assertStringContainsString('BYPASSRLS', $output);
        }
        $this->assertDirectoryDoesNotExist(storage_path('app/exports'));
    }

    public function test_forced_row_level_security_is_refused_for_a_plain_owner(): void
    {
        config(['database.connections.production.username' => 'app_owner', 'database.connections.production.password' => self::productionPassword('app_owner')]);
        $this->assertSame(0, $this->sync(['--dump-only' => true])[0]);

        $this->sourceSql('ALTER TABLE app.documents FORCE ROW LEVEL SECURITY');

        foreach ([[], ['--dump-only' => true]] as $options) {
            $this->assertRefused('app.documents', $options);
        }
    }

    public function test_a_source_that_does_not_identify_itself(): void
    {
        $this->sourceSql('REVOKE EXECUTE ON FUNCTION pg_control_system() FROM PUBLIC');

        $this->assertRefused('Cannot identify the source cluster');

        [$exit, $output] = $this->sync(['--dump-only' => true]);
        $this->assertSame(0, $exit, $output);
        $this->assertSame(400, $this->restoredCount($this->onlyExport(), 'sales.orders'));
    }

    public function test_source_and_target_on_the_same_server_are_refused(): void
    {
        self::$production->sql('CREATE DATABASE precious');
        config([
            'database.connections.local.port' => self::$production->port(),
            'mox3-utils.postgres.admin_username' => self::$production->superuser,
            'mox3-utils.postgres.admin_password' => self::$production->password,
        ]);

        foreach (['precious' => 'same cluster', self::SOURCE_DB => 'with itself'] as $database => $message) {
            config(['database.connections.local.database' => $database]);
            $this->assertRefused($message);
        }
        // Over ssh only the servers themselves can tell.
        config(['database.connections.local.database' => self::SOURCE_DB]);
        $this->mode('ssh');
        $this->assertRefused('same cluster');

        $this->assertSame('400', $this->sourceSql('SELECT count(*) FROM sales.orders'));
        $this->assertSame("postgres\nprecious\nsource_app", self::$production->sql('SELECT datname FROM pg_database WHERE NOT datistemplate ORDER BY 1'));
    }

    /** The port leads to a server that passes every other check, as a forward to a third server would. */
    #[DataProvider('tunnelHosts')]
    public function test_a_tunnel_that_listens_on_the_targets_port_is_refused(string $host): void
    {
        config(['database.connections.local.host' => $host]);
        $port = $this->forwardTarget('ssh', self::$local->port());
        $seen = $this->workDir.'/psql-ran';
        $this->postgresConfig(['bin_dir' => $this->wrap('psql', 'touch '.escapeshellarg($seen).'; feed "$@"')]);

        $output = $this->assertRefused("is listening on {$host}:{$port}");
        $this->assertMatchesRegularExpression('/Refusing to import: ssh \(process \d+\)/', $output);
        $this->assertFileDoesNotExist($seen, 'A client connected before the refusal.');

        $this->assertSame(0, $this->sync(['--dump-only' => true])[0]);
        // Nor does a dump contact the target: here nothing listens.
        config(['database.connections.local.port' => PgCluster::freePort()]);
        $this->assertSame(0, $this->sync(['--dump-only' => true])[0]);
    }

    /** @return list<array{0: string}> */
    public static function tunnelHosts(): array
    {
        return [['127.0.0.1'], ['localhost']];
    }

    public function test_the_same_forward_under_a_name_that_is_no_tunnel_imports(): void
    {
        $this->forwardTarget('limactl', self::$local->port());

        $this->assertSyncs();
        $this->assertFullCopy();
    }

    public function test_a_tunnel_that_opens_during_the_sync_stops_the_swap(): void
    {
        $this->forwardTarget('limactl', self::$local->port(), 'ssh', self::$local->port());
        $this->switchAfterRestore();

        $this->assertRefused('Refusing to import: ssh (process');
        $this->assertFileExists($this->workDir.'/ready');
    }

    public function test_a_port_that_comes_to_lead_to_another_server_stops_the_next_script(): void
    {
        // The admin login works there too, so only the system identifier tells them apart.
        self::$production->sql('CREATE ROLE '.PgCluster::quoteIdent(self::$local->superuser).' SUPERUSER LOGIN PASSWORD '.PgCluster::quoteLiteral(self::$local->password));
        $list = 'SELECT oid, datname FROM pg_database ORDER BY 1';
        $before = self::$production->sql($list);
        $this->forwardTarget('limactl', self::$local->port(), 'limactl', self::$production->port());
        $this->switchAfterRestore();

        [$exit, $output] = $this->sync();

        $this->assertSame(1, $exit, $output);
        $this->assertFileExists($this->workDir.'/ready');
        $this->assertStringContainsString('this is not the Postgres server seen at the start of the sync', $output);
        $this->assertStringContainsString('may be left on the local server', $output); // it cannot get there to clean up
        $this->assertSame($before, self::$production->sql($list));
        $this->assertSame(self::CANARY, $this->localSql('SELECT note FROM public.local_canary'));
    }

    public function test_a_tunnel_on_the_local_server_port_is_refused(): void
    {
        $sshLog = $this->mode('tunnel');
        $this->setEnv('PRODUCTION_TUNNEL_LOCAL_PORT', (string) self::$local->port());

        $this->assertRefused('both use local port');
        $this->assertSame('', file_get_contents($sshLog));
    }

    public function test_an_occupied_tunnel_port_is_refused(): void
    {
        $sshLog = $this->mode('tunnel');
        $other = stream_socket_server("tcp://127.0.0.1:{$this->tunnelPort}");

        try {
            $this->assertRefused("port {$this->tunnelPort} is already in use", checkOpen: false);
            $this->assertRefused("port {$this->tunnelPort} is already in use", ['--dump-only' => true], checkOpen: false);
        } finally {
            fclose($other);
        }
        $this->assertSame('', file_get_contents($sshLog));
    }

    public function test_targets_that_are_not_local_are_refused(): void
    {
        foreach (['192.0.2.1' => 'is not local', '127.0.0.1,192.0.2.1' => 'is not local'] as $host => $message) {
            config(['database.connections.local.host' => $host]);
            $this->assertRefused($message);
        }
        config(['database.connections.local.host' => '127.0.0.1']);
        $this->setEnv('LOCAL_ACCESS', 'ssh');
        $this->assertRefused('never through ssh or a tunnel');
        $this->setEnv('LOCAL_ACCESS', null);

        foreach (['postgres', 'template1', 'mox3sync_x'] as $database) {
            config(['database.connections.local.database' => $database]);
            $this->assertRefused("[{$database}]");
        }
        self::$local->sql('CREATE DATABASE upkeep');
        config(['database.connections.local.database' => 'upkeep']);
        $this->postgresConfig(['maintenance_database' => 'upkeep']);
        $this->assertRefused('maintenance database');
    }

    public function test_a_missing_role_is_refused_with_the_sql_to_create_it(): void
    {
        $this->sourceSql('CREATE ROLE only_there NOINHERIT; GRANT SELECT ON sales.orders TO only_there');

        $this->assertRefused('CREATE ROLE "only_there" NOLOGIN NOINHERIT;');
        $this->assertSame('0', self::$local->sql("SELECT count(*) FROM pg_roles WHERE rolname = 'only_there'"));
        $this->assertDirectoryDoesNotExist(storage_path('app/exports'));
    }

    public function test_a_failing_restore(): void
    {
        $this->postgresConfig(['bin_dir' => $this->wrapRestore('"$real" "$@"; echo "disk full" >&2; exit 1')]);

        $this->assertRefused('disk full');
        $this->assertRefused('disk full', ['--keep-dump' => true], exports: 1);
    }

    public function test_a_source_that_changes_during_the_dump(): void
    {
        $bin = $this->wrapRestore('"$real" "$@" && PGDATABASE="$PGDATABASE" '.escapeshellarg(self::$local->binDir.'/psql').' -Xqw -c "DROP TABLE inventory.audit CASCADE"');
        $this->postgresConfig(['bin_dir' => $bin]);

        $this->assertRefused('differs from the source');
    }

    public function test_a_damaged_dump_is_never_kept(): void
    {
        $bin = $this->wrap('pg_dump', 'file="${@: -1}"; "$real" "$@" && head -c 900 "$file" > "$file.x" && cat "$file.x" > "$file" && rm "$file.x"');
        $this->postgresConfig(['bin_dir' => $bin]);

        foreach ([['--keep-dump' => true], ['--dump-only' => true]] as $options) {
            $this->assertRefused('damaged or incomplete', $options);
        }
    }

    public function test_an_unknown_swap_keeps_everything(): void
    {
        $down = $this->workDir.'/down';
        $bin = $this->wrap('psql', "if [ -e '{$down}' ]; then echo 'server down' >&2; exit 2; fi; case \"\$sql\" in *'RENAME TO'*) touch '{$down}'; exit 2;; *) feed \"\$@\";; esac");
        $this->postgresConfig(['bin_dir' => $bin]);

        [$exit, $output] = $this->sync(['--backup' => true]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('may or may not have happened', $output);
        $this->assertStringNotContainsString('was not changed', $output);
        $this->assertNoTrace($output);
        $this->assertCount(2, $this->exports());
        foreach ($this->exports() as $file) {
            $this->assertStringContainsString($file, $output);
        }
        $this->assertSame('1', self::$local->sql("SELECT count(*) FROM pg_database WHERE datname LIKE 'mox3sync%'"));
        $this->assertSame(self::CANARY, $this->localSql('SELECT note FROM public.local_canary'));
    }

    public function test_an_old_database_that_cannot_be_dropped_is_only_a_warning(): void
    {
        $bin = $this->wrap('psql', 'case "$sql" in *"DROP DATABASE IF EXISTS"*_old*) echo "no drop" >&2; exit 3;; *) feed "$@";; esac');
        $this->postgresConfig(['bin_dir' => $bin]);

        [$exit, $output] = $this->sync();

        $this->assertSame(0, $exit, $output);
        $this->assertMatchesRegularExpression('/Database mox3sync_[0-9a-f]{12}_old may be left on the local server: no drop/', $output);
        $this->assertStringContainsString('Import complete', $output);
        $this->assertSameDataAsSource();
    }

    public function test_leftovers_are_listed_and_kept(): void
    {
        self::$local->sql('CREATE DATABASE mox3sync_0123456789ab_old');

        [$exit, $output] = $this->sync();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Databases left by an earlier sync: mox3sync_0123456789ab_old', $output);
        $this->assertStringContainsString('1 (above)', $output);
        $this->assertSame('mox3sync_0123456789ab_old', self::$local->sql("SELECT datname FROM pg_database WHERE datname LIKE 'mox3sync%'"));
    }

    public function test_open_connections_are_listed_and_closed(): void
    {
        $other = new \PDO('pgsql:host=127.0.0.1;port='.self::$local->port().';dbname=local_app;sslmode=disable;application_name=tableplus', 'app_ro', self::localPassword('app_ro'));
        $pid = $other->query('SELECT pg_backend_pid()')->fetchColumn();

        [$exit, $output] = $this->sync();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("pid {$pid} (app_ro, tableplus)", $output);
        $this->expectException(\PDOException::class);
        $other->query('SELECT 1');
    }

    #[DataProvider('modes')]
    public function test_a_production_app_is_refused(string $mode): void
    {
        $sshLog = $this->mode($mode);

        foreach ([[], ['--dump-only' => true], ['--backup' => true]] as $options) {
            config(['app.env' => 'production']);
            $this->assertRefused('does not run in a production app', $options);
            config(['app.env' => 'local']);

            $env = $this->app['env'];
            $this->app['env'] = 'production';
            $this->assertRefused('does not run in a production app', $options);
            $this->app['env'] = $env;
        }
        $this->assertSame('', file_get_contents($sshLog));
    }

    #[DataProvider('interruptions')]
    public function test_an_interruption(string $stage, string $mode, int $signal, bool $wholeGroup, array $options): void
    {
        $mark = $this->workDir.'/mark';
        $hang = "\"\$real\" \"\$@\"; echo \$\$ > '{$mark}.x'; mv '{$mark}.x' '{$mark}'; exec sleep 60";
        $bin = match ($stage) {
            'dump' => $this->wrap('pg_dump', $hang),
            'backup' => $this->wrap('pg_dump', "[ \"\$PGDATABASE\" = local_app ] || exec \"\$real\" \"\$@\"; {$hang}"),
            'verify' => $this->wrap('pg_restore', $hang),
            'restore' => $this->wrapRestore($hang),
        };
        $this->mode($mode, $bin);
        $this->postgresConfig(['bin_dir' => $bin]);

        $process = $this->startSync($options);
        $this->waitFor($process, static fn (): bool => is_file($mark));
        $stages = self::$local->sql("SELECT count(*) FROM pg_database WHERE datname LIKE 'mox3sync%'");
        $this->assertSame($stage === 'restore' ? '1' : '0', $stages);
        $this->assertNotSame([], $this->exports());

        posix_kill($wholeGroup ? -$process->getPid() : $process->getPid(), $signal);
        $exit = $process->wait();

        $output = $process->getOutput().$process->getErrorOutput();
        $this->assertSame(130, $exit, $output);
        $this->assertStringContainsString('Interrupted.', $output);
        $this->assertSame(! in_array('--dump-only', $options, true), str_contains($output, 'The local database was not changed.'));
        $this->assertNoTrace($output);
        $this->assertSame([], $this->exports());
        $this->assertFalse(posix_kill((int) file_get_contents($mark), 0), 'The client still runs.');
        $this->assertNothingOpen();
        $this->assertLocalUntouched();
    }

    /** @return array<string, array{0: string, 1: string, 2: int, 3: bool, 4: list<string>}> */
    public static function interruptions(): array
    {
        return [
            'SIGTERM during the dump' => ['dump', 'direct', SIGTERM, false, ['--force']],
            'SIGINT during the dump' => ['dump', 'direct', SIGINT, false, ['--force']],
            'Ctrl-C during the dump' => ['dump', 'direct', SIGINT, true, ['--force']],
            'SIGHUP during the dump' => ['dump', 'direct', SIGHUP, true, ['--force']],
            'SIGTERM during the dump over ssh' => ['dump', 'ssh', SIGTERM, false, ['--force']],
            'Ctrl-C during the dump over ssh' => ['dump', 'ssh', SIGINT, true, ['--force']],
            'SIGTERM during the dump through a tunnel' => ['dump', 'tunnel', SIGTERM, false, ['--force']],
            'Ctrl-C during the dump through a tunnel' => ['dump', 'tunnel', SIGINT, true, ['--force']],
            'SIGINT during dump-only' => ['dump', 'direct', SIGINT, false, ['--dump-only']],
            'SIGTERM during the check of a dump to keep' => ['verify', 'direct', SIGTERM, false, ['--dump-only']],
            'SIGTERM during the backup' => ['backup', 'direct', SIGTERM, false, ['--force', '--backup']],
            'SIGTERM during the restore' => ['restore', 'direct', SIGTERM, false, ['--force']],
            'SIGINT during the restore' => ['restore', 'direct', SIGINT, false, ['--force']],
            'Ctrl-C during the restore' => ['restore', 'tunnel', SIGINT, true, ['--force']],
        ];
    }

    public function test_ctrl_c_during_the_swap_does_not_stop_it(): void
    {
        $mark = $this->workDir.'/mark';
        $bin = $this->wrap('psql', "case \"\$sql\" in *'RENAME TO'*) touch '{$mark}'; sleep 1; feed \"\$@\";; *) feed \"\$@\";; esac");
        $this->postgresConfig(['bin_dir' => $bin]);

        $process = $this->startSync(['--force']);
        $this->waitFor($process, static fn (): bool => is_file($mark));
        posix_kill($process->getPid(), SIGINT);
        posix_kill($process->getPid(), SIGTERM);

        $this->assertSame(0, $process->wait(), $process->getOutput().$process->getErrorOutput());
        $this->assertStringContainsString('Import complete', $process->getOutput());
        $this->assertFullCopy();
        $this->assertSame([], $this->exports());
    }

    #[DataProvider('promptSignals')]
    public function test_a_signal_at_the_prompt(string $mode, int $signal): void
    {
        $this->mode($mode);
        $input = new InputStream;

        $process = $this->startSync([], $input);
        $this->waitFor($process, static fn (): bool => str_contains($process->getOutput(), 'Proceed?'));
        usleep(300000); // until it waits for input
        posix_kill($process->getPid(), $signal);
        $this->waitFor($process, static fn (): bool => ! $process->isRunning(), 5, mayEnd: true);
        $input->close();

        $this->assertSame(128 + $signal, $process->getExitCode());
        $this->assertNothingOpen();
        $this->assertLocalUntouched();
        $this->assertSame([], $this->exports());
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function promptSignals(): array
    {
        return ['SIGINT' => ['direct', SIGINT], 'SIGINT, tunnel' => ['tunnel', SIGINT], 'SIGTERM, tunnel' => ['tunnel', SIGTERM]];
    }

    public function test_ctrl_c_while_the_tunnel_opens(): void
    {
        $this->mode('tunnel');
        // An ssh that never listens.
        $mark = $this->workDir.'/mark';
        file_put_contents($this->workDir.'/ssh/bin/ssh', "#!/bin/bash\ntouch '{$mark}'\nexec sleep 60\n");

        $process = $this->startSync(['--force']);
        $this->waitFor($process, static fn (): bool => is_file($mark));
        posix_kill(-$process->getPid(), SIGINT);

        $this->assertSame(130, $process->wait(), $process->getOutput().$process->getErrorOutput());
        $this->assertLocalUntouched();
    }

    public function test_the_previous_signal_handlers_come_back(): void
    {
        $handler = static function (): void {};
        $signals = [SIGINT, SIGTERM, SIGHUP];
        $saved = array_map(pcntl_signal_get_handler(...), $signals);
        foreach ($signals as $signal) {
            pcntl_signal($signal, $handler);
        }

        try {
            $this->sync(['--dump-only' => true]);

            foreach ($signals as $signal) {
                $this->assertSame($handler, pcntl_signal_get_handler($signal));
            }
        } finally {
            foreach ($signals as $i => $signal) {
                pcntl_signal($signal, $saved[$i]);
            }
        }
    }

    /**
     * Run the command in this process, with --force unless the options say otherwise.
     *
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string} exit code and output
     */
    private function sync(array $options = []): array
    {
        $exit = Artisan::call('db:sync-production', $options + ['--force' => true]);

        return [$exit, Artisan::output()];
    }

    private function assertSyncs(): void
    {
        [$exit, $output] = $this->sync();

        $this->assertSame(0, $exit, $output);
        $this->assertNothingOpen();
    }

    /**
     * The sync fails with this message and has changed nothing.
     *
     * @param  int  $exports  how many files it may leave
     */
    private function assertRefused(string $message, array $options = [], int $exports = 0, bool $checkOpen = true): string
    {
        $before = count($this->exports());

        [$exit, $output] = $this->sync($options);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString($message, $output);
        $this->assertNoTrace($output);
        $this->assertNoSecrets($output);
        $this->assertLocalUntouched();
        $this->assertCount($before + $exports, $this->exports());
        if ($checkOpen) {
            $this->assertNothingOpen();
        }

        return $output;
    }

    private function assertFullCopy(string $database = self::LOCAL_DB): void
    {
        $this->assertSameDataAsSource($database);
        $this->assertRolesMatchSource($database);
        $this->assertNoStagingDatabases();
    }

    /** No password file, remote temp directory or tunnel is left. */
    private function assertNothingOpen(): void
    {
        $this->assertSame($this->passFilesBefore, self::passFiles());
        $this->assertSame([], glob($this->remoteTmpDir().'/*') ?: []);
        if ($this->tunnelPort !== null) {
            $this->assertFalse(@fsockopen('127.0.0.1', $this->tunnelPort, $errno, $error, 1), 'The tunnel still listens.');
        }
    }

    private function assertNoTrace(string $output): void
    {
        $this->assertDoesNotMatchRegularExpression('/^\s*#\d+ |Stack trace|\.php[:(]\d+/m', $output);
    }

    private function assertNoSecrets(string $output): void
    {
        $file = $this->workDir.'/output.txt';
        file_put_contents($file, $output);
        $this->assertFileHasNoSecrets($file, [self::SOURCE_PASSWORD, self::LOCAL_ADMIN_PASSWORD, self::localPassword('app_owner'), self::productionPassword('app_owner')]);
    }

    /** @return list<string> password files (the test clusters are directories with the same prefix) */
    private static function passFiles(): array
    {
        return array_values(array_filter(glob(sys_get_temp_dir().'/mox3pg_*') ?: [], is_file(...)));
    }

    /** @return string log of the ssh calls */
    private function mode(string $mode, ?string $remoteBinDir = null): string
    {
        $log = $this->installSshShim($remoteBinDir);
        $port = $this->useMode($mode);
        $this->tunnelPort = $mode === 'tunnel' ? $port : null;

        return $log;
    }

    /** Point the default connection at a forwarder that looks like the named process. @return int its port */
    private function forwardTarget(string $name, int $to, string $nextName = 'limactl', ?int $next = null): int
    {
        $port = PgCluster::freePort();
        $support = __DIR__.'/support';
        $this->forwarder = new Process(['/bin/bash', "{$support}/switching-forwarder.sh", $this->workDir, PHP_BINARY, "{$support}/forwarder.php", $port, $name, $to, $nextName, $next ?? $to]);
        $this->forwarder->start();
        $this->waitFor($this->forwarder, fn (): bool => is_file($this->workDir.'/started'));
        config(['database.connections.local.port' => $port]);

        return $port;
    }

    /** Make the forwarder switch between the restore and the checks that follow it. */
    private function switchAfterRestore(): void
    {
        [$go, $ready] = [escapeshellarg($this->workDir.'/go'), escapeshellarg($this->workDir.'/ready')];
        $this->postgresConfig(['bin_dir' => $this->wrapRestore("\"\$real\" \"\$@\" || exit; touch {$go}; for ((i = 0; i < 600; i++)); do [ -e {$ready} ] && exit; sleep 0.05; done; exit 1")]);
    }

    /** @param  array<string, mixed>  $settings */
    private function postgresConfig(array $settings): void
    {
        config(['mox3-utils.postgres' => $settings + config('mox3-utils.postgres')]);
    }

    private function usePlainSourceLogin(string $sql): void
    {
        self::$production->sql('CREATE ROLE '.self::PLAIN.' LOGIN PASSWORD '.PgCluster::quoteLiteral(self::PLAIN_PASSWORD).";\n{$sql}");
        config(['database.connections.production.username' => self::PLAIN, 'database.connections.production.password' => self::PLAIN_PASSWORD]);
    }

    /** Clients for the ssh host that always use this port: there, 127.0.0.1 is another machine. */
    private function remoteClientsOnPort(int $port): string
    {
        $dir = $this->workDir.'/remote';
        mkdir($dir, 0700);
        foreach (['psql', 'pg_dump'] as $name) {
            file_put_contents("{$dir}/{$name}", "#!/bin/bash\nexport PGPORT={$port}\nexec ".escapeshellarg(self::$production->binDir."/{$name}").' "$@"'."\n");
            chmod("{$dir}/{$name}", 0700);
        }

        return $dir;
    }

    /** A pg_restore that behaves oddly when it restores, not when it checks a file. */
    private function wrapRestore(string $body): string
    {
        return $this->wrap('pg_restore', "case \" \$* \" in *' -d '*) {$body};; *) exec \"\$real\" \"\$@\";; esac");
    }

    /** @return list<string> */
    private function exports(): array
    {
        return glob(storage_path('app/exports/*')) ?: [];
    }

    private function onlyExport(): string
    {
        $files = $this->exports();
        $this->assertCount(1, $files);

        return $files[0];
    }

    /** Rows of a table in a dump, restored into a database named "restored". */
    private function restoredCount(string $file, string $table): int
    {
        self::$local->sql('CREATE DATABASE restored TEMPLATE template0');
        $passFile = PgPassFile::create(self::$local->password);
        $endpoint = new PgEndpoint('127.0.0.1', self::$local->port(), self::$local->superuser, self::$local->password, 'restored', 'disable');
        try {
            (new PgRunner)->run(
                PgCommands::restoreArgs(self::$local->binDir.'/pg_restore', $file, 'restored'),
                PgCommands::env($endpoint, $passFile->path(), false),
            );
        } finally {
            $passFile->remove();
        }

        return (int) self::$local->sql("SELECT count(*) FROM {$table}", 'restored');
    }

    private function restoreList(string $file): string
    {
        return (new PgRunner)->run([self::$local->binDir.'/pg_restore', '--list', $file])->stdout;
    }

    /** Run the command in a process of its own. @param  list<string>  $arguments */
    private function startSync(array $arguments, ?InputStream $input = null): Process
    {
        $setup = $this->workDir.'/setup.json';
        touch($setup);
        chmod($setup, 0600);
        file_put_contents($setup, json_encode([
            'autoload' => dirname(__DIR__, 2).'/vendor/autoload.php',
            'storage' => storage_path(),
            'config' => [
                'database.default' => config('database.default'),
                'database.connections' => config('database.connections'),
                'logging.default' => 'null',
                'mox3-utils' => config('mox3-utils'),
            ],
            'arguments' => $arguments,
        ], JSON_THROW_ON_ERROR));

        $process = new Process([PHP_BINARY, __DIR__.'/support/run-sync.php', $setup], null, null, $input, 90);
        $process->start();

        return $process;
    }

    /** @param  callable(): bool  $condition */
    private function waitFor(Process $process, callable $condition, int $seconds = 30, bool $mayEnd = false): void
    {
        $deadline = microtime(true) + $seconds;
        while (! $condition()) {
            $ended = ! $mayEnd && ! $process->isRunning();
            if ($ended || microtime(true) > $deadline) {
                $process->isRunning() && posix_kill(-$process->getPid(), SIGKILL);
                $this->fail(($ended ? 'The process ended: ' : 'Timed out: ').$process->getOutput().$process->getErrorOutput());
            }
            usleep(20000);
        }
    }
}
