<?php

namespace Mox3\Utils\Tests\Feature;

use Mox3\Utils\Mox3UtilsServiceProvider;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class SyncProductionPostgresGuardTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [Mox3UtilsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $pg = static fn (string $db): array => [
            'driver' => 'pgsql', 'host' => 'pg.example.invalid', 'port' => 5432,
            'username' => 'u', 'password' => 'p', 'database' => $db,
        ];
        // No clients, so no test here can connect to anything.
        $app['config']->set('mox3-utils.postgres.bin_dir', '/nonexistent');
        $app['config']->set('database.default', 'pglocal');
        $app['config']->set('database.connections.pglocal', array_merge($pg('local_app'), ['host' => '127.0.0.1']));
        $app['config']->set('database.connections.pgprod', $pg('prod_app'));
        $app['config']->set('database.connections.pgurl', ['driver' => 'pgsql', 'url' => 'postgres://u:p@pg.example.invalid:5432/prod_url']);
        $app['config']->set('database.connections.pgonlyurl', ['url' => 'postgres://u:p@pg.example.invalid:5432/prod_url']);
        $app['config']->set('database.connections.mysqlsrc', [
            'driver' => 'mysql', 'host' => 'db.example.invalid', 'port' => 3306,
            'username' => 'u', 'password' => 'p', 'database' => 'prod_mysql',
        ]);
        $app['config']->set('database.connections.mysqlodd', [
            'driver' => 'mysql', 'url' => 'mysql://%%%:::/', 'database' => 'x',
        ]);
        $app['config']->set('database.connections.sqlite2', ['driver' => 'sqlite', 'database' => ':memory:']);
    }

    #[DataProvider('refusedOptions')]
    public function test_refused_option_exits_one_naming_it(array $args, string $name): void
    {
        $this->artisan('db:sync-production', ['--source-connection' => 'pgprod'] + $args)
            ->expectsOutputToContain($name)
            ->assertExitCode(1);
    }

    public static function refusedOptions(): array
    {
        return [
            'push-remote' => [['--push-remote' => true, '--force' => true], '--push-remote'],
            'target-connection' => [['--target-connection' => 'pglocal'], '--target-connection'],
            'databases' => [['--databases' => ['a']], '--databases'],
            'strip-foreign-keys' => [['--strip-foreign-keys' => true], '--strip-foreign-keys'],
            'read-only-source' => [['--read-only-source' => true], '--read-only-source'],
            'trim-logs' => [['--trim-logs' => true], '--trim-logs'],
            'trim-table' => [['--trim-table' => ['a:b']], '--trim-table'],
            'log-days' => [['--log-days' => '10'], '--log-days'],
            'data-only' => [['--data-only' => true], '--data-only'],
        ];
    }

    public function test_sqlite_source_message_is_unchanged(): void
    {
        $this->artisan('db:sync-production', ['--source-connection' => 'sqlite2', '--dump-only' => true])
            ->expectsOutputToContain('not a configured MySQL connection')
            ->assertExitCode(1);
    }

    public function test_postgres_source_with_mysql_target_is_refused(): void
    {
        $this->app['config']->set('database.default', 'mysqlsrc');
        $this->artisan('db:sync-production', ['--source-connection' => 'pgprod', '--force' => true])
            ->expectsOutputToContain('must be a Postgres connection')
            ->assertExitCode(1);
    }

    public function test_postgres_source_with_sqlite_target_is_refused(): void
    {
        $this->app['config']->set('database.default', 'sqlite2');
        $this->artisan('db:sync-production', ['--source-connection' => 'pgprod', '--force' => true])
            ->expectsOutputToContain('must be a Postgres connection')
            ->assertExitCode(1);
    }

    public function test_mysql_source_with_pgsql_default_target_gets_todays_error(): void
    {
        $this->artisan('db:sync-production', ['--source-connection' => 'mysqlsrc', '--force' => true])
            ->expectsOutputToContain("Connection 'pglocal' is not a configured MySQL connection")
            ->assertExitCode(1);
    }

    public function test_mysql_source_with_odd_url_stays_on_mysql_path(): void
    {
        $this->artisan('db:sync-production', ['--source-connection' => 'mysqlodd', '--push-remote' => true, '--force' => true])
            ->expectsOutputToContain('requires --target-connection')
            ->assertExitCode(1);
    }

    public function test_url_only_postgres_source_takes_postgres_path(): void
    {
        $this->artisan('db:sync-production', ['--source-connection' => 'pgonlyurl', '--force' => true])
            ->expectsOutputToContain('No working psql')
            ->assertExitCode(1);
    }

    public function test_url_postgres_source_dump_only_takes_postgres_path(): void
    {
        $this->artisan('db:sync-production', ['--source-connection' => 'pgurl', '--dump-only' => true])
            ->expectsOutputToContain('No working psql')
            ->assertExitCode(1);
    }

    public function test_ssh_access_without_target_is_refused(): void
    {
        putenv('PGPROD_ACCESS=ssh');
        $_ENV['PGPROD_ACCESS'] = 'ssh';
        try {
            $this->artisan('db:sync-production', ['--source-connection' => 'pgprod', '--dump-only' => true])
                ->expectsOutputToContain('no ssh target')
                ->assertExitCode(1);
        } finally {
            putenv('PGPROD_ACCESS');
            unset($_ENV['PGPROD_ACCESS']);
        }
    }

    public function test_tunnel_access_missing_settings_is_refused(): void
    {
        putenv('PGPROD_ACCESS=tunnel');
        $_ENV['PGPROD_ACCESS'] = 'tunnel';
        try {
            $this->artisan('db:sync-production', ['--source-connection' => 'pgprod', '--dump-only' => true])
                ->expectsOutputToContain('PGPROD_TUNNEL_LOCAL_PORT')
                ->assertExitCode(1);
        } finally {
            putenv('PGPROD_ACCESS');
            unset($_ENV['PGPROD_ACCESS']);
        }
    }

    public function test_refuses_when_config_says_production(): void
    {
        config(['app.env' => 'production']);
        $this->assertNotSame('production', $this->app->environment());

        $this->assertRefusedInProduction();
    }

    public function test_refuses_when_the_application_says_production(): void
    {
        config(['app.env' => 'local']);
        $this->app['env'] = 'production';

        $this->assertRefusedInProduction();
    }

    private function assertRefusedInProduction(): void
    {
        config(['database.connections.prodguard' => [
            'driver' => 'pgsql', 'host' => 'db.example.com', 'username' => 'u', 'password' => 'p', 'database' => 'app',
        ]]);

        foreach ([[], ['--dump-only' => true], ['--force' => true]] as $options) {
            $this->artisan('db:sync-production', ['--source-connection' => 'prodguard'] + $options)
                ->expectsOutputToContain('does not run in a production app')
                ->assertExitCode(1);
        }
    }

    public function test_cached_config_is_refused(): void
    {
        $file = sys_get_temp_dir().'/mox3_cached_config_'.bin2hex(random_bytes(4)).'.php';
        $set = static function (?string $value): void {
            putenv($value === null ? 'APP_CONFIG_CACHE' : "APP_CONFIG_CACHE={$value}");
            unset($_ENV['APP_CONFIG_CACHE'], $_SERVER['APP_CONFIG_CACHE']);
            if ($value !== null) {
                $_ENV['APP_CONFIG_CACHE'] = $_SERVER['APP_CONFIG_CACHE'] = $value;
            }
        };
        $set($file);
        $clients = $this->fakeClients();

        try {
            touch($file);
            $this->app->forgetInstance('config_loaded_from_cache'); // newer Laravel remembers
            foreach ([['--force' => true], ['--dump-only' => true]] as $options) {
                $this->artisan('db:sync-production', ['--source-connection' => 'pgprod'] + $options)
                    ->expectsOutputToContain('php artisan config:clear')
                    ->assertExitCode(1);
            }
            $this->assertFileDoesNotExist("{$clients}/ran");

            // Not cached: the same run gets past it, to the clients.
            unlink($file);
            $this->app->forgetInstance('config_loaded_from_cache');
            $this->artisan('db:sync-production', ['--source-connection' => 'pgprod', '--dump-only' => true])
                ->doesntExpectOutputToContain('config:clear')
                ->assertExitCode(1);
            $this->assertFileExists("{$clients}/ran");
        } finally {
            $set(null);
            @unlink($file);
            array_map(unlink(...), glob("{$clients}/*"));
            rmdir($clients);
        }
    }

    /** Clients that only record that they ran. @return string their directory, set as bin_dir */
    private function fakeClients(): string
    {
        $dir = sys_get_temp_dir().'/mox3_clients_'.bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        foreach (['psql', 'pg_dump', 'pg_restore'] as $name) {
            file_put_contents("{$dir}/{$name}", "#!/bin/sh\ntouch '{$dir}/ran'\nexit 2\n");
            chmod("{$dir}/{$name}", 0700);
        }
        config(['mox3-utils.postgres.bin_dir' => $dir]);

        return $dir;
    }
}
