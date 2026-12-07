<?php

namespace Mox3\Utils\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Mox3\Utils\Console\Commands\SyncProductionDatabase;
use Mox3\Utils\Mox3UtilsServiceProvider;
use Mox3\Utils\Tests\Support\SshShim;
use Orchestra\Testbench\TestCase;

/** What --push-remote may erase. Fake clients only; every host is .invalid. */
class SyncProductionPushTest extends TestCase
{
    private SshShim $shim;

    protected function setUp(): void
    {
        $this->shim = new SshShim;
        parent::setUp();
        $this->app->bind(SyncProductionDatabase::class, fn () => new class extends SyncProductionDatabase
        {
            protected function binary(string $name): string
            {
                return $name;
            }
        });
        $this->app->useStoragePath($this->shim->dir.'/storage');
        $this->shim->env('SHIM_LOCK_SEEN', 'moxlock=0');
        $this->shim->env('SHIM_CONTENTS', '3');
        $this->shim->env('SHIM_MARKED', '1');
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
        foreach (['production', 'staging', 'other'] as $name) {
            $app['config']->set("database.connections.{$name}", [
                'driver' => 'mysql', 'host' => "{$name}.invalid", 'port' => 3306,
                'username' => 'u', 'password' => 'p', 'database' => "{$name}_app",
            ]);
        }
        $app['config']->set('mox3-utils.push_remote_targets', ['staging', 'other', 'production', 'Prod', 'live']);
    }

    private function connection(string $name, array $config): void
    {
        $base = $this->app['config']->get('database.connections.other');
        $this->app['config']->set("database.connections.{$name}", $config + $base);
    }

    /** @return array{0:int, 1:string} */
    private function push(array $options = []): array
    {
        $code = Artisan::call('db:sync-production', $options + ['--push-remote' => true, '--target-connection' => 'staging', '--force' => true]);

        return [$code, Artisan::output()];
    }

    private function assertRefused(string $message, array $options = [], bool $beforeAnyProcess = false): void
    {
        [$code, $output] = $this->push($options);
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString($message, $output);
        $this->assertSame('', $this->shim->log('mysqldump'));
        $this->assertStringNotContainsString('DROP', $this->shim->log('mysql'));
        $this->assertStringNotContainsString('CREATE', $this->shim->log('mysql'));
        if ($beforeAnyProcess) {
            $this->assertSame('', $this->shim->log('mysql').$this->shim->log('ssh'));
        }
    }

    private function assertPushed(array $options = []): string
    {
        [$code, $output] = $this->push($options);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('DROP DATABASE', $this->shim->log('mysql'));

        return $output;
    }

    public function test_production_is_never_a_target_whatever_the_config_says(): void
    {
        $this->connection('Prod', []);
        $this->connection('live', []);
        foreach ([null, [], 'live', ['LIVE']] as $list) {
            $this->app['config']->set('mox3-utils.production_connections', $list);
            foreach ($list === null || $list === [] ? ['production', 'Prod'] : ['production', 'Prod', 'live'] as $name) {
                $this->assertRefused('production connection', ['--target-connection' => $name, '--source-connection' => 'other'], true);
            }
        }
    }

    public function test_target_on_the_server_of_a_production_connection_is_refused_whatever_the_names(): void
    {
        $this->connection('staging', ['host' => 'PRODUCTION.invalid']);
        $this->assertRefused("'production'", ['--source-connection' => 'other'], true);
        $this->assertRefused("'production'", ['--databases' => ['app:billing']], true);
    }

    public function test_target_on_the_sources_server_is_refused_whatever_the_names(): void
    {
        $this->connection('staging', ['host' => 'other.invalid']);
        $this->assertRefused("'other'", ['--source-connection' => 'other', '--databases' => ['app:billing']], true);
    }

    public function test_production_behind_a_url_or_split_hosts_is_still_found(): void
    {
        foreach ([
            ['url' => 'mysql://u:p@staging.invalid:3306/x'],
            ['read' => ['host' => ['a.invalid', 'staging.invalid']], 'write' => ['host' => 'b.invalid']],
            ['write' => [['host' => 'staging.invalid']]],
            ['driver' => 'mariadb', 'host' => 'staging.invalid'],
            ['driver' => 'pgsql', 'host' => 'staging.invalid', 'port' => 5432],
        ] as $config) {
            $this->connection('production', $config);
            $this->assertRefused("'production'", ['--source-connection' => 'other'], true);
        }
    }

    public function test_every_protected_server_is_asked_live(): void
    {
        $this->connection('live', ['host' => 'live.invalid']);
        $this->app['config']->set('mox3-utils.production_connections', ['live', 'absent']);
        $this->assertPushed(['--source-connection' => 'other']);
        foreach (['other', 'production', 'live'] as $name) {
            $this->assertMatchesRegularExpression("/--host={$name}.invalid .*IS_USED_LOCK/", $this->shim->log('mysql'));
        }
    }

    public function test_live_match_or_no_answer_is_refused(): void
    {
        $this->shim->env('SHIM_LOCK_SEEN', 'moxlock=1');
        $this->assertRefused('same server');
        $this->shim->env('SHIM_LOCK_SEEN', '');
        $this->assertRefused('could not confirm');
    }

    public function test_tunnel_port_already_in_use_is_refused(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $this->shim->env('PRODUCTION_ACCESS', 'tunnel');
        $this->shim->env('PRODUCTION_SSH', 'b@bastion.invalid');
        $this->shim->env('PRODUCTION_TUNNEL_REMOTE', 'db.invalid:3306');
        $this->shim->env('PRODUCTION_TUNNEL_LOCAL_PORT', substr(strrchr(stream_socket_get_name($listener, false), ':'), 1));
        $this->assertRefused('already in use', ['--source-connection' => 'other']);
    }

    public function test_non_mysql_production_gets_the_settings_check_only(): void
    {
        $this->connection('production', ['driver' => 'pgsql', 'host' => 'pg.invalid']);
        $this->assertPushed(['--source-connection' => 'other']);
        $this->assertStringNotContainsString('pg.invalid', $this->shim->log('mysql'));
    }

    public function test_unmarked_target_is_refused_with_the_sql_to_run(): void
    {
        $this->shim->env('SHIM_MARKED', '');
        $this->assertRefused('CREATE TABLE `b`.`mox3_sync_target` (id TINYINT PRIMARY KEY);', ['--databases' => ['x:a,y:b']]);
    }

    public function test_unreadable_target_is_refused(): void
    {
        $this->shim->env('SHIM_CONTENTS', '');
        $this->assertRefused('could not be read');
    }

    public function test_empty_target_needs_no_marker(): void
    {
        $this->shim->env('SHIM_CONTENTS', '0');
        $this->shim->env('SHIM_MARKED', '');
        $this->assertPushed();
    }

    public function test_marker_is_checked_in_the_reset_then_created_before_the_import(): void
    {
        $output = $this->assertPushed();
        $this->assertStringNotContainsString('WARNING', $output);
        $this->assertMatchesRegularExpression(
            '/--skip-force -e SELECT 1 FROM `staging_app`.`mox3_sync_target` LIMIT 0;.*DROP DATABASE.*CREATE TABLE `staging_app`.`mox3_sync_target`.*\n.*--init-command=SELECT 1 FROM `staging_app`.`mox3_sync_target` LIMIT 0/',
            $this->shim->log('mysql')
        );
        $this->assertStringContainsString('--ignore-table=production_app.mox3_sync_target', $this->shim->log('mysqldump'));
    }

    public function test_marked_source_warns(): void
    {
        $this->shim->env('SHIM_SOURCE_MARKED', '1');
        $this->assertStringContainsString('WARNING', $this->assertPushed());
    }

    public function test_marker_is_never_dumped_not_even_as_a_trimmed_table(): void
    {
        foreach (['direct', 'ssh'] as $access) {
            $this->shim->env('PRODUCTION_ACCESS', $access);
            $this->shim->env('PRODUCTION_SSH', 'f@h.invalid');
            foreach ([[], ['--trim-logs' => true, '--trim-table' => ['mox3_sync_target:created_at', 'audit:created_at']]] as $trim) {
                if ($access === 'direct' && $trim !== []) {
                    continue; // introspects over PDO; trimmedDump is the same code
                }
                file_put_contents($this->shim->dir.'/mysqldump.log', '');
                file_put_contents($this->shim->dir.'/bin/mysql', "#!/bin/bash\ncase \"\$*\" in *information_schema.tables*) printf 'audit\\nmox3_sync_target\\n';; *) printf 'audit\\tcreated_at\\tdatetime\\nmox3_sync_target\\tcreated_at\\tdatetime\\n';; esac\n");
                $this->assertSame(0, Artisan::call('db:sync-production', ['--dump-only' => true] + $trim), Artisan::output());
                $log = $this->shim->log('mysqldump');
                $this->assertStringContainsString('--ignore-table=production_app.mox3_sync_target', $log);
                $this->assertDoesNotMatchRegularExpression('/ mox3_sync_target\b/', $log);
                $this->assertSame($trim === [] ? 1 : 2, substr_count($log, "\n"));
            }
        }
    }
}
