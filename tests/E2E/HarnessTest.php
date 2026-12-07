<?php

namespace Mox3\Utils\Tests\E2E;

use Illuminate\Support\Facades\DB;
use Mox3\Utils\DbSync\SshTunnel;
use PHPUnit\Framework\AssertionFailedError;
use Symfony\Component\Process\Process;

class HarnessTest extends E2ETestCase
{
    public function test_two_separate_clusters_run_from_temp_dirs(): void
    {
        self::$production->assertOurs();
        self::$local->assertOurs();

        $systemId = 'SELECT system_identifier FROM pg_control_system()';
        $this->assertNotSame(self::$production->sql($systemId), self::$local->sql($systemId));
        $this->assertNotContains(5432, [self::$production->port(), self::$local->port()]);
        $this->assertSame('prod_root', self::$production->sql('SELECT current_user'));
        $this->assertSame('local_root', self::$local->sql('SELECT current_user'));
        $this->assertSame('127.0.0.1', self::$local->sql('SHOW listen_addresses'));
        $this->assertSame('', self::$local->sql('SHOW unix_socket_directories'));
    }

    public function test_a_wrong_password_is_rejected(): void
    {
        $this->expectExceptionMessage('password authentication failed');

        self::$local->sql('SELECT 1', 'postgres', 'local_root', 'wrong-password');
    }

    public function test_fixture_loads_on_both_sides(): void
    {
        $this->assertSame('7', $this->sourceSql(
            "SELECT count(*) FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'"
        ));
        $this->assertSame('6', $this->sourceSql(
            "SELECT count(*) FROM pg_namespace WHERE pg_get_userbyid(nspowner) = 'app_owner'"
        ));
        $this->assertSame('400', $this->sourceSql('SELECT count(*) FROM sales.orders'));
        $this->assertSame('256', $this->sourceSql('SELECT length(avatar) FROM app.customers WHERE id = 1'));
        $this->assertSame('Zoë Ünïcode 東京 🚀', $this->sourceSql('SELECT name FROM app.customers WHERE id = 1'));
        $this->assertSame('A-1|10|9', $this->sourceSql('SELECT sku, old_stock, new_stock FROM inventory.audit'));
        $this->assertSame('app, sales, "Mixed Case", public', $this->sourceSql('SHOW search_path'));
        $this->assertSame('sales, app, public', $this->sourceSql('SHOW search_path', 'app_rw'));
        $this->assertLocalUntouched();
    }

    public function test_roles_and_privileges_behave_as_the_fixture_says(): void
    {
        foreach ([self::$production, self::$local] as $cluster) {
            $this->assertSame("app_owner\napp_ro\napp_rw", $cluster->sql(
                "SELECT rolname FROM pg_roles WHERE rolname LIKE 'app\\_%' ORDER BY 1"
            ));
            $this->assertSame("app_ro|app_rw\napp_rw|app_owner", $cluster->sql(
                "SELECT roleid::regrole, member::regrole FROM pg_auth_members WHERE member::regrole::text LIKE 'app%' ORDER BY 1::text"
            ));
        }

        $this->assertSame('2', $this->sourceSql('SELECT count(*) FROM app.documents', 'app_ro'));
        $this->assertSame('4', $this->sourceSql('SELECT count(*) FROM app.documents', 'app_owner'));
        $this->assertSame('2', $this->sourceSql('SELECT billing.count_private_notes()', 'app_ro'));
        $this->assertSame('3', $this->sourceSql('SELECT count(email) FROM app.customers', 'app_ro'));

        foreach (['SELECT tax_number FROM app.customers', 'SELECT * FROM billing.private_notes'] as $denied) {
            try {
                $this->sourceSql($denied, 'app_ro');
                $this->fail("app_ro could run: {$denied}");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }
    }

    public function test_laravel_connections_reach_the_clusters(): void
    {
        $this->assertSame(4, DB::connection('production')->table('app.documents')->count());
        $this->assertSame(self::SOURCE_USER, DB::connection('production')->scalar('SELECT current_user'));
        $this->assertSame(self::CANARY, DB::table('public.local_canary')->value('note'));
        $this->assertSame('app_owner', DB::scalar('SELECT current_user'));
        $this->assertStringStartsWith($this->workDir, storage_path());
    }

    public function test_wipe_clears_what_tests_leave_behind(): void
    {
        // In this order: creating a slot waits for open prepared transactions.
        $this->localSql("SELECT pg_create_logical_replication_slot('left_over', 'pgoutput')");
        $this->localSql("BEGIN; CREATE TABLE t (id int); PREPARE TRANSACTION 'left''over'");
        self::$local->sql('CREATE ROLE "Stray Role"; CREATE DATABASE mox3sync_abc_new; GRANT CREATE ON DATABASE postgres TO "Stray Role"; GRANT app_ro TO "Stray Role"');

        self::$local->wipe();

        $this->assertSame('postgres', self::$local->sql('SELECT datname FROM pg_database WHERE NOT datistemplate'));
        $this->assertSame('local_root', self::$local->sql("SELECT rolname FROM pg_roles WHERE rolname !~ '^pg_'"));
        $this->assertSame('0', self::$local->sql('SELECT count(*) FROM pg_replication_slots'));
    }

    public function test_inherited_pg_variables_do_not_redirect_the_harness(): void
    {
        $this->setEnv('PGHOSTADDR', '192.0.2.1');
        $this->setEnv('PGSERVICE', 'nope');

        self::$local->assertOurs();
        $this->assertLocalUntouched();
    }

    public function test_env_helper_sets_and_clears_production_variables(): void
    {
        $this->setProductionEnv(['ACCESS' => 'tunnel', 'TUNNEL_LOCAL_PORT' => 1234]);
        $this->assertSame('tunnel', env('PRODUCTION_ACCESS'));
        $this->assertSame('1234', getenv('PRODUCTION_TUNNEL_LOCAL_PORT'));

        $this->setProductionEnv(['ACCESS' => 'ssh']);
        $this->assertSame('ssh', env('PRODUCTION_ACCESS'));
        $this->assertNull(env('PRODUCTION_TUNNEL_LOCAL_PORT'));
        $this->assertFalse(getenv('PRODUCTION_TUNNEL_LOCAL_PORT'));
    }

    public function test_ps_wrapper_passes_a_clean_run_and_runs_the_real_client(): void
    {
        [$bin, $log] = $this->makePsWrappers();

        $process = new Process(["{$bin}/psql", '--version']);
        $process->mustRun();

        $this->assertStringContainsString('PostgreSQL', $process->getOutput());
        $this->assertPsLogClean($log, [self::SOURCE_PASSWORD, self::LOCAL_ADMIN_PASSWORD]);
    }

    public function test_ps_wrapper_detects_a_planted_secret(): void
    {
        $secret = self::SOURCE_PASSWORD;
        $planted = [
            'plain' => $secret,
            'base64' => base64_encode($secret),
            'pgpass line' => '*:*:*:*:'.strtr($secret, ['\\' => '\\\\', ':' => '\\:']),
            'base64 of a pgpass line' => base64_encode('*:*:*:*:'.strtr($secret, ['\\' => '\\\\', ':' => '\\:'])."\n"),
            'base64 at offset 1' => base64_encode('x'.$secret.'tail'),
            'base64 at offset 2' => base64_encode('xy'.$secret.'tail'),
            'shell quoted' => 'PGPASSWORD='.escapeshellarg($secret),
        ];
        [$bin, $log] = $this->makePsWrappers();

        foreach ($planted as $how => $argument) {
            file_put_contents($log, '');
            (new Process(["{$bin}/psql", '--version', $argument]))->run();

            $caught = false;
            try {
                $this->assertPsLogClean($log, [$secret]);
            } catch (AssertionFailedError $e) {
                $caught = true;
                $this->assertStringContainsString('Secret #0 found', $e->getMessage());
                $this->assertStringNotContainsString($secret, $e->getMessage());
            }
            $this->assertTrue($caught, "Not detected: {$how}");
        }
    }

    public function test_ssh_shim_runs_a_script_that_reaches_production(): void
    {
        [$bin, $psLog] = $this->makePsWrappers();
        $log = $this->installSshShim($bin);
        $this->setEnv('PGHOSTADDR', '192.0.2.1'); // must not reach the "remote" shell
        $pass = $this->remoteTmpDir().'/pass';
        $script = implode("\n", [
            'umask 077',
            "echo '*:*:*:*:".self::productionPassword('app_ro')."' > '{$pass}'",
            "export PGPASSFILE='{$pass}' PGHOST=127.0.0.1 PGPORT=".self::$production->port(),
            "psql -XAtw -U app_ro -d source_app -c 'SELECT count(*) FROM sales.orders'",
            '',
        ]);

        $process = new Process(
            ['ssh', '-o', 'StrictHostKeyChecking=accept-new', '--', 'deploy@db.example.com', 'bash', '-s'],
            null, null, $script
        );
        $process->mustRun();

        $this->assertSame('400', trim($process->getOutput()));
        $this->assertStringContainsString('-- deploy@db.example.com bash -s', (string) file_get_contents($log));
        $this->assertPsLogClean($psLog, [self::productionPassword('app_ro')]);
    }

    public function test_ssh_shim_refuses_a_script_passed_in_argv(): void
    {
        $this->installSshShim();

        $process = new Process(['ssh', 'deploy@db.example.com', 'echo hello']);
        $process->run();

        $this->assertSame(255, $process->getExitCode());
    }

    public function test_tunnel_forwarder_reaches_production_and_closes(): void
    {
        $log = $this->installSshShim();
        $port = PgCluster::freePort();
        $tunnel = new SshTunnel('deploy@db.example.com', '127.0.0.1:'.self::$production->port(), $port);

        $tunnel->open();
        try {
            config(['database.connections.production.port' => $port]);
            DB::purge('production');
            $this->assertSame(400, DB::connection('production')->table('sales.orders')->count());
            // More than one socket buffer, to exercise the copy loop.
            $big = DB::connection('production')->scalar("SELECT repeat('x', 3000000)");
            $this->assertSame(3000000, strlen($big));
            DB::purge('production');
        } finally {
            $tunnel->close();
        }

        $this->assertStringContainsString("-L {$port}:127.0.0.1:", (string) file_get_contents($log));
        $this->assertFalse(@fsockopen('127.0.0.1', $port, $errno, $error, 1));
    }

    public function test_stop_leaves_no_process_and_no_directory(): void
    {
        $cluster = PgCluster::start('short-lived', 'temp_root', 'temp-root-password');
        $pid = $cluster->pid();
        $port = $cluster->port();
        $this->assertTrue(posix_kill($pid, 0));

        $cluster->stop();
        $cluster->stop();

        $this->assertFalse(posix_kill($pid, 0));
        $this->assertDirectoryDoesNotExist($cluster->dir);
        $this->assertFalse(@fsockopen('127.0.0.1', $port, $errno, $error, 1));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('endings')]
    public function test_a_process_that_dies_cleans_up_its_cluster(string $ending, ?int $signal): void
    {
        $code = sprintf(
            'require %s; $c = %s::start("child", "child_root", "child-root-password");'
            .'echo json_encode([$c->pid(), $c->dir]), "\n"; %s',
            var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true),
            '\\'.PgCluster::class,
            $signal === null ? 'throw new Exception("boom");' : 'while (true) { usleep(50000); }',
        );
        $process = new Process([PHP_BINARY, '-r', $code], null, null, null, 60);
        $process->start();
        $process->waitUntil(static fn (string $type, string $out): bool => str_contains($out, "]\n"));
        $this->assertSame(1, preg_match('/^\[.*\]$/m', $process->getOutput(), $match), $process->getErrorOutput());
        [$pid, $dir] = json_decode($match[0], true);

        if ($signal !== null) {
            $process->signal($signal);
        }
        $process->wait();

        $this->assertFalse($process->isSuccessful());
        $this->assertFalse(posix_kill($pid, 0), "Server still running after {$ending}");
        $this->assertDirectoryDoesNotExist($dir);
    }

    /** @return array<string, array{0: string, 1: int|null}> */
    public static function endings(): array
    {
        return [
            'SIGINT' => ['SIGINT', SIGINT],
            'SIGTERM' => ['SIGTERM', SIGTERM],
            'exception' => ['an exception', null],
        ];
    }
}
