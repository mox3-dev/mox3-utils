<?php

namespace Mox3\Utils\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Mox3\Utils\Console\Commands\SyncProductionDatabase;
use Mox3\Utils\Mox3UtilsServiceProvider;
use Mox3\Utils\Tests\Support\SshShim;
use Orchestra\Testbench\TestCase;

/**
 * Refusals come before any tunnel, process, dump or drop. Every endpoint here
 * is a closed port or an .invalid name, and ssh is a shim that logs its calls.
 */
class SyncProductionSafetyTest extends TestCase
{
    private SshShim $shim;

    protected function setUp(): void
    {
        $this->shim = new SshShim;
        parent::setUp();
        // The fake clients, never an installed one.
        $this->app->bind(SyncProductionDatabase::class, fn () => new class extends SyncProductionDatabase
        {
            protected function binary(string $name): string
            {
                return $name;
            }
        });
        $this->app->useStoragePath($this->shim->dir.'/storage');
        $this->shim->env('PRODUCTION_ACCESS', 'ssh');
        $this->shim->env('PRODUCTION_SSH', 'forge@prod.invalid');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->shim->restore();
    }

    protected function getPackageProviders($app): array
    {
        return [Mox3UtilsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $connection = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'username' => 'u', 'password' => 'p'];
        $app['config']->set('database.default', 'mysql');
        $app['config']->set('database.connections.mysql', $connection + ['database' => 'local_app']);
        $app['config']->set('database.connections.production', $connection + ['database' => 'prod_app']);
        $app['config']->set('database.connections.staging', ['host' => 'staging.invalid'] + $connection + ['database' => 'staging_app']);
    }

    private function assertRefused(string $message, array $options): void
    {
        $this->assertSame(1, Artisan::call('db:sync-production', $options));
        $this->assertStringContainsString($message, Artisan::output());
        $this->assertSame('', $this->shim->log('ssh'), 'nothing may run before a refusal');
        $this->assertDirectoryDoesNotExist($this->shim->dir.'/storage/app/exports');
    }

    /** The guards let it through: it gets as far as calling ssh, which fails on purpose. */
    private function assertReachesSsh(array $options): void
    {
        $this->shim->env('SHIM_SSH_EXIT', '99');
        Artisan::call('db:sync-production', $options);
        $this->assertNotSame('', $this->shim->log('ssh'), Artisan::output());
    }

    public function test_production_app_refuses_every_mode(): void
    {
        $push = ['--push-remote' => true, '--target-connection' => 'staging', '--force' => true];
        $this->app['config']->set('mox3-utils.push_remote_targets', ['staging']);

        foreach (['production', 'PROD'] as $env) {
            // What --env=local does on a production server: the detected name
            // changes, config('app.env') does not. Then the other way around.
            foreach ([[$env, 'local'], ['local', $env]] as [$config, $detected]) {
                $this->app['config']->set('app.env', $config);
                $this->app['env'] = $detected;
                foreach ([['--dump-only' => true], ['--force' => true], ['--dump-only' => true, '--force' => true], $push] as $options) {
                    $this->assertRefused('production', $options);
                }
            }
        }
    }

    public function test_default_import_refuses_a_remote_host_even_with_force(): void
    {
        $this->app['config']->set('database.connections.mysql.host', 'db.invalid');
        $this->assertRefused('mox3-utils.local_hosts', ['--force' => true]);
    }

    public function test_default_import_refuses_tunnel_and_ssh_access_even_with_force(): void
    {
        foreach (['tunnel', 'ssh'] as $access) {
            $this->shim->env('MYSQL_ACCESS', $access);
            $this->shim->env('MYSQL_SSH', 'forge@prod.invalid');
            $this->shim->env('MYSQL_TUNNEL_REMOTE', 'db.invalid:3306');
            $this->shim->env('MYSQL_TUNNEL_LOCAL_PORT', '1');
            $this->assertRefused("uses '{$access}' access", ['--force' => true]);
        }
    }

    public function test_listed_local_host_is_allowed(): void
    {
        $this->app['config']->set('database.connections.mysql.host', 'mysql.invalid');
        $this->app['config']->set('mox3-utils.local_hosts', ['mysql.invalid']);
        $this->assertReachesSsh(['--force' => true]);
    }

    public function test_ordinary_local_import_is_allowed(): void
    {
        $this->assertReachesSsh(['--force' => true]);
    }

    /** @return array{0:int, 1:string} exit code and output of a run where both ends have a 'prod_app' */
    private function runWithSharedName(string $connection, string $lockSeen, array $options = []): array
    {
        $this->app['config']->set("database.connections.{$connection}.database", 'prod_app');
        $this->shim->env('SHIM_LOCK_SEEN', $lockSeen);

        return [Artisan::call('db:sync-production', ['--force' => true] + $options), Artisan::output()];
    }

    private function assertNothingDumpedOrDropped(): void
    {
        $this->assertSame('', $this->shim->log('mysqldump'));
        $this->assertStringNotContainsString('DROP DATABASE', $this->shim->log('mysql'));
    }

    public function test_same_name_on_another_server_imports(): void
    {
        [$code, $output] = $this->runWithSharedName('mysql', 'moxlock=0');
        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('Could not confirm', $output);
        $this->assertMatchesRegularExpression('/--host=127.0.0.1 --port=1 -e .*DROP DATABASE IF EXISTS `prod_app`/', $this->shim->log('mysql'));
    }

    public function test_same_name_on_the_same_live_server_is_refused_before_any_dump(): void
    {
        [$code, $output] = $this->runWithSharedName('mysql', 'moxlock=1');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('are the same server', $output);
        $this->assertNothingDumpedOrDropped();
    }

    public function test_unanswered_server_check_warns_on_a_local_import(): void
    {
        [$code, $output] = $this->runWithSharedName('mysql', '');
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Could not confirm', $output);
    }

    public function test_unanswered_server_check_stops_a_push(): void
    {
        $this->app['config']->set('mox3-utils.push_remote_targets', ['staging']);
        [$code, $output] = $this->runWithSharedName('staging', '', ['--push-remote' => true, '--target-connection' => 'staging']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('could not confirm', $output);
        $this->assertNothingDumpedOrDropped();
    }

    public function test_push_remote_is_off_until_the_target_is_listed(): void
    {
        $options = ['--push-remote' => true, '--target-connection' => 'staging', '--force' => true];
        $this->assertRefused('mox3-utils.push_remote_targets', $options);

        // An older published config, cached without the new keys.
        $this->app['config']->set('mox3-utils', ['trim_tables' => []]);
        $this->assertRefused('mox3-utils.push_remote_targets', $options);

        $this->app['config']->set('mox3-utils.push_remote_targets', ['staging']);
        $this->shim->env('SHIM_LOCK_SEEN', 'moxlock=0');
        $this->assertReachesSsh($options);
    }

    public function test_push_remote_over_a_tunnel_works_once_listed(): void
    {
        $this->app['config']->set('database.connections.db_migration', $this->app['config']->get('database.connections.staging'));
        $this->app['config']->set('mox3-utils.push_remote_targets', ['db_migration']);
        $this->shim->env('DB_MIGRATION_ACCESS', 'tunnel');
        $this->shim->env('DB_MIGRATION_TUNNEL_SSH', 'b@bastion.invalid');
        $this->shim->env('DB_MIGRATION_TUNNEL_REMOTE', 'migration.invalid:3306');
        $this->shim->env('DB_MIGRATION_TUNNEL_LOCAL_PORT', '1');

        try {
            $this->assertReachesSsh(['--push-remote' => true, '--target-connection' => 'db_migration', '--force' => true]);
        } catch (\RuntimeException $e) {
            // The shim is not a real tunnel.
            $this->assertStringContainsString('SSH tunnel exited early', $e->getMessage());
        }
        $this->assertStringContainsString('1:migration.invalid:3306', $this->shim->log('ssh'));
    }

    public function test_listed_push_target_still_needs_force(): void
    {
        $this->app['config']->set('mox3-utils.push_remote_targets', ['staging']);
        $this->assertRefused('--force', ['--push-remote' => true, '--target-connection' => 'staging']);
    }

    public function test_later_bad_pair_is_refused_before_the_first_runs(): void
    {
        $this->shim->env('PRODUCTION_ACCESS', 'direct');
        $this->assertRefused("overwrite 'b'", ['--force' => true, '--databases' => ['a:x,b']]);
    }

    /** A listener on the target's port, as lsof reports it. The process id does not exist. */
    private function listener(string $command, string $file = 'lsof.out'): void
    {
        file_put_contents("{$this->shim->dir}/{$file}", "p99999999\nc{$command}\nf5\nn127.0.0.1:1\n");
    }

    public function test_default_import_refuses_a_tunnel_on_the_targets_port_even_with_force(): void
    {
        $this->listener('ssh');
        $this->assertRefused('ssh (process 99999999) is listening on 127.0.0.1:1', ['--force' => true]);

        // A listed name that resolves to this machine (tests cannot edit the hosts file).
        $this->app['config']->set('database.connections.mysql.host', '127.1');
        $this->app['config']->set('mox3-utils.local_hosts', ['127.1']);
        $this->assertRefused('is listening', ['--force' => true]);
    }

    public function test_local_listener_or_a_socket_imports(): void
    {
        $this->listener('mysqld');
        $this->assertReachesSsh(['--force' => true]);

        unlink($this->shim->dir.'/ssh.log');
        $this->listener('ssh');
        $this->app['config']->set('database.connections.mysql.host', 'localhost');
        $this->assertReachesSsh(['--force' => true]);
    }

    public function test_dump_only_ignores_the_listener(): void
    {
        $this->listener('ssh');
        $this->assertSame(0, Artisan::call('db:sync-production', ['--dump-only' => true]), Artisan::output());
    }

    public function test_tunnel_opened_during_the_dump_stops_the_drop(): void
    {
        $this->listener('ssh', 'lsof-late.out');
        $this->assertSame(1, Artisan::call('db:sync-production', ['--force' => true]));
        $this->assertStringContainsString('is listening', Artisan::output());
        $this->assertNotSame('', $this->shim->log('mysqldump'));
        $this->assertStringNotContainsString('DROP DATABASE', $this->shim->log('mysql'));
    }

    /** @return array{0:int, 1:string} a default import, whose database names differ */
    private function import(string $lockSeen, array $options = []): array
    {
        $this->shim->env('SHIM_LOCK_SEEN', $lockSeen);

        return [Artisan::call('db:sync-production', ['--force' => true] + $options), Artisan::output()];
    }

    public function test_remote_source_on_the_same_live_server_is_refused_whatever_the_names(): void
    {
        [$code, $output] = $this->import('moxlock=1');
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString("the same server as 'production'", $output);
        $this->assertNothingDumpedOrDropped();

        [$code, $output] = $this->import('');
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Could not confirm', $output);
    }

    public function test_each_remote_production_server_is_asked_once(): void
    {
        $connection = $this->app['config']->get('database.connections.staging');
        foreach (['live' => 'live.invalid', 'live_ro' => 'live.invalid', 'here' => '127.0.0.1', 'sail' => 'mysql.invalid'] as $name => $host) {
            $this->app['config']->set("database.connections.{$name}", ['host' => $host, 'port' => 2, 'database' => $name] + $connection);
        }
        $this->app['config']->set('mox3-utils.production_connections', ['live', 'live_ro', 'here', 'sail']);
        $this->app['config']->set('mox3-utils.local_hosts', ['mysql.invalid']);

        [$code, $output] = $this->import('moxlock=0', ['--source-connection' => 'staging']);
        $this->assertSame(0, $code, $output);
        $log = $this->shim->log('mysql');
        $this->assertSame(3, substr_count($log, 'IS_USED_LOCK'), $log); // staging, production over ssh, live
        $this->assertSame(1, preg_match_all('/--host=live.invalid .*IS_USED_LOCK/', $log));

        [$code, $output] = $this->import('moxlock=1', ['--source-connection' => 'here']);
        $this->assertSame(1, $code, $output);
    }

    public function test_local_to_local_copy_asks_nothing(): void
    {
        $this->shim->env('PRODUCTION_ACCESS', 'direct');
        [$code, $output] = $this->import('moxlock=1');
        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('IS_USED_LOCK', $this->shim->log('mysql'));
    }

    public function test_source_behind_a_tunnel_opened_by_hand_is_asked(): void
    {
        $this->shim->env('PRODUCTION_ACCESS', 'direct');
        $this->app['config']->set('database.connections.mysql.host', 'localhost');
        $this->listener('ssh');
        [$code, $output] = $this->import('moxlock=1');
        $this->assertSame(1, $code, $output);
    }

    public function test_unusable_second_production_connection_only_warns(): void
    {
        $this->shim->env('PRODUCTION_ACCESS', 'tunnel');
        $this->shim->env('PRODUCTION_TUNNEL_REMOTE', 'db.invalid:3306');
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        // Port 1 is the target's own: a tunnel there would become the target.
        foreach (['1', substr(strrchr(stream_socket_get_name($listener, false), ':'), 1)] as $port) {
            $this->shim->env('PRODUCTION_TUNNEL_LOCAL_PORT', $port);
            [$code, $output] = $this->import('moxlock=0', ['--source-connection' => 'staging']);
            $this->assertSame(0, $code, $output);
            $this->assertStringContainsString("Could not confirm that the target is a different server from 'production'", $output);
            $this->assertSame('', $this->shim->log('ssh'));
        }

        $this->app['config']->set('database.connections.production.url', 'mysql://u:p@h:99999999/x');
        [$code, $output] = $this->import('moxlock=0', ['--source-connection' => 'staging']);
        $this->assertSame(0, $code, $output);
    }
}
