<?php

namespace Mox3\Utils\Tests\E2E;

use Illuminate\Support\Facades\DB;
use Mox3\Utils\Mox3UtilsServiceProvider;
use Orchestra\Testbench\TestCase;

/**
 * Base for tests that need real Postgres. Opt in with MOX3_PG_E2E=1.
 *
 * Two throwaway clusters are started once per phpunit process and reset before
 * every test. Never uses an .env file or a server this harness did not create.
 */
abstract class E2ETestCase extends TestCase
{
    protected const SOURCE_DB = 'source_app';

    protected const LOCAL_DB = 'local_app';

    protected const SOURCE_USER = 'sync_reader';

    /** Distinctive, and hostile to pgpass, shell, SQL and base64 handling. */
    protected const SOURCE_PASSWORD = 'S3ntinel:p\\w\'q"$HOME-x7';

    protected const LOCAL_ADMIN_PASSWORD = 'L0calRoot:p\\w\'q"$HOME-k4';

    private const PROD_ADMIN_PASSWORD = 'pr0d-root-test-password';

    protected const APP_ROLES = ['app_owner', 'app_rw', 'app_ro'];

    protected const CANARY = 'local data, not production';

    /** @var bool never read an .env file */
    protected $loadEnvironmentVariables = false;

    protected static ?PgCluster $production = null;

    protected static ?PgCluster $local = null;

    /** Temp dir for this test: storage, shims, logs. Deleted in tearDown. */
    protected string $workDir = '';

    /** @var array<string, array{0: string|false, 1: mixed, 2: mixed}> */
    private array $savedEnv = [];

    public static function setUpBeforeClass(): void
    {
        if (getenv('MOX3_PG_E2E') !== '1') {
            self::markTestSkipped('Set MOX3_PG_E2E=1 to run the Postgres end-to-end tests.');
        }

        parent::setUpBeforeClass();

        self::$production ??= PgCluster::start('production', 'prod_root', self::PROD_ADMIN_PASSWORD);
        self::$local ??= PgCluster::start('local', 'local_root', self::LOCAL_ADMIN_PASSWORD);
    }

    protected function setUp(): void
    {
        foreach (PgCluster::inheritedPgEnv() as $name) {
            $this->setEnv($name, null);
        }
        $this->setProductionEnv([]);

        $this->workDir = PgCluster::scratchDir('e2e');

        $this->resetClusters();

        parent::setUp();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->app) {
                DB::purge('production');
                DB::purge('local');
            }
            parent::tearDown();
        } finally {
            foreach ($this->savedEnv as $name => $saved) {
                $this->restoreEnv($name, $saved);
            }
            $this->savedEnv = [];
            if ($this->workDir !== '') {
                PgCluster::deleteTree($this->workDir);
                $this->workDir = '';
            }
        }
    }

    protected function getPackageProviders($app): array
    {
        return [Mox3UtilsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $storage = $this->workDir.'/storage';
        foreach (['app', 'logs', 'framework/cache', 'framework/views', 'framework/sessions'] as $dir) {
            @mkdir("{$storage}/{$dir}", 0700, true);
        }
        $app->useStoragePath($storage);

        $pgsql = [
            'driver' => 'pgsql', 'host' => '127.0.0.1', 'charset' => 'utf8', 'prefix' => '',
            'search_path' => 'public', 'sslmode' => 'disable',
        ];
        $config = $app['config'];
        $config->set('logging.default', 'null');
        $config->set('database.default', 'local');
        $config->set('database.connections', [
            'production' => $pgsql + [
                'port' => self::$production->port(), 'database' => self::SOURCE_DB,
                'username' => self::SOURCE_USER, 'password' => self::SOURCE_PASSWORD,
            ],
            'local' => $pgsql + [
                'port' => self::$local->port(), 'database' => self::LOCAL_DB,
                'username' => 'app_owner', 'password' => self::localPassword('app_owner'),
            ],
        ]);
        $config->set('mox3-utils.postgres', [
            'admin_username' => self::$local->superuser,
            'admin_password' => self::$local->password,
            'maintenance_database' => 'postgres',
            'bin_dir' => self::$local->binDir,
        ]);
        $config->set('mox3-utils.local_hosts', []);
    }

    protected static function productionPassword(string $role): string
    {
        return "prod-{$role}-password";
    }

    protected static function localPassword(string $role): string
    {
        return "local-{$role}-password";
    }

    /** SQL on the source database, as prod_root unless an app role is named. */
    protected function sourceSql(string $sql, ?string $role = null): string
    {
        return self::$production->sql($sql, self::SOURCE_DB, $role, $role === null ? null : self::productionPassword($role));
    }

    /** SQL on the local database, as local_root unless an app role is named. */
    protected function localSql(string $sql, ?string $role = null): string
    {
        return self::$local->sql($sql, self::LOCAL_DB, $role, $role === null ? null : self::localPassword($role));
    }

    /** The local database still holds exactly what it started with. */
    protected function assertLocalUntouched(): void
    {
        $this->assertSame(self::CANARY, $this->localSql('SELECT note FROM public.local_canary'));
        $this->assertSame('1|local order', $this->localSql('SELECT id, note FROM sales.orders'));
        $this->assertNoStagingDatabases();
    }

    protected function assertNoStagingDatabases(): void
    {
        $this->assertSame('', self::$local->sql("SELECT datname FROM pg_database WHERE datname LIKE 'mox3sync%'"));
    }

    /**
     * Set the source connection's PRODUCTION_* variables (names without the
     * prefix, e.g. ['ACCESS' => 'ssh']). Any not given are unset. Undone in tearDown.
     *
     * @param  array<string, string|int>  $values
     */
    protected function setProductionEnv(array $values): void
    {
        foreach (array_keys(getenv() + $_ENV + $_SERVER) as $name) {
            if (str_starts_with((string) $name, 'PRODUCTION_')) {
                $this->setEnv((string) $name, null);
            }
        }
        foreach ($values as $name => $value) {
            $this->setEnv('PRODUCTION_'.$name, (string) $value);
        }
    }

    /** Set (or with null, unset) an environment variable until tearDown. */
    protected function setEnv(string $name, ?string $value): void
    {
        $this->savedEnv[$name] ??= [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];

        $this->restoreEnv($name, [$value ?? false, $value, $value]);
    }

    /**
     * Put a fake `ssh` first on PATH. It runs `bash -s` on this machine with a
     * clean environment, or a TCP forwarder for -N -L.
     *
     * @param  string|null  $remoteBinDir  clients the "remote" side uses first, e.g. makePsWrappers()
     * @return string log file with one line of argv per call
     */
    protected function installSshShim(?string $remoteBinDir = null): string
    {
        $dir = $this->workDir.'/ssh';
        foreach (['bin', 'home', 'tmp'] as $sub) {
            mkdir("{$dir}/{$sub}", 0700, true);
        }
        $log = "{$dir}/argv.log";
        touch($log);

        $remotePath = implode(':', array_filter([$remoteBinDir, self::$production->binDir, '/usr/bin', '/bin']));
        $this->writeScript("{$dir}/bin/ssh", strtr((string) file_get_contents(__DIR__.'/support/ssh-shim.sh'), [
            '@LOG@' => escapeshellarg($log),
            '@PHP@' => escapeshellarg(PHP_BINARY),
            '@FORWARDER@' => escapeshellarg(__DIR__.'/support/forwarder.php'),
            '@HOME@' => escapeshellarg("{$dir}/home"),
            '@TMP@' => escapeshellarg($this->remoteTmpDir()),
            '@PATH@' => escapeshellarg($remotePath),
        ]));
        $this->setEnv('PATH', "{$dir}/bin:".getenv('PATH'));

        return $log;
    }

    /** TMPDIR of the fake remote shell. macOS `mktemp -d` ignores TMPDIR unless given a template. */
    protected function remoteTmpDir(): string
    {
        return $this->workDir.'/ssh/tmp';
    }

    /**
     * A bin dir whose clients record the whole process list, then exec the
     * real binary. Use as `mox3-utils.postgres.bin_dir` and as the ssh shim's bin dir.
     *
     * @return array{0: string, 1: string} [bin dir, log file]
     */
    protected function makePsWrappers(): array
    {
        $dir = $this->workDir.'/ps';
        mkdir("{$dir}/bin", 0700, true);
        $log = "{$dir}/ps.log";
        touch($log);

        foreach (['psql', 'pg_dump', 'pg_restore'] as $binary) {
            $this->writeScript("{$dir}/bin/{$binary}", implode("\n", [
                '#!/bin/bash',
                '/bin/ps -axww -o command >> '.escapeshellarg($log),
                'exec '.escapeshellarg(self::$local->binDir.'/'.$binary).' "$@"',
                '',
            ]));
        }

        return ["{$dir}/bin", $log];
    }

    /**
     * The log exists, recorded at least one client call, and holds none of the
     * secrets: plain, escaped (pgpass, shell, ps) or base64, alone or embedded.
     *
     * @param  list<string>  $secrets
     */
    protected function assertPsLogClean(string $log, array $secrets): void
    {
        $this->assertMatchesRegularExpression('/psql|pg_dump|pg_restore/', (string) file_get_contents($log), 'No client ran.');
        $this->assertFileHasNoSecrets($log, $secrets);
    }

    /** @param  list<string>  $secrets */
    protected function assertFileHasNoSecrets(string $file, array $secrets): void
    {
        $contents = (string) file_get_contents($file);
        foreach ($secrets as $i => $secret) {
            foreach (self::secretForms($secret) as $label => $form) {
                // Not assertStringNotContainsString: it would print the log.
                $this->assertFalse(str_contains($contents, $form), "Secret #{$i} found ({$label}) in ".basename($file));
            }
        }
    }

    /** @return array<string, string> */
    private static function secretForms(string $secret): array
    {
        if (strlen($secret) < 8) {
            throw new \InvalidArgumentException('Secret too short to search for reliably.');
        }

        $doubled = static fn (string $s): string => str_replace('\\', '\\\\', $s);
        $texts = [
            'plain' => $secret,
            'pgpass' => strtr($secret, ['\\' => '\\\\', ':' => '\\:']),
            'shell' => str_replace("'", "'\\''", $secret),
            'sql' => str_replace("'", "''", $secret),
        ];

        $forms = [];
        foreach ($texts as $label => $text) {
            $forms[$label] = $text;
            $forms[$label.', backslashes doubled'] = $doubled($text); // how macOS ps prints them

            // Base64 of the text at each of the three alignments inside a longer
            // string, without the edge characters its neighbors would change.
            foreach ([0, 1, 2] as $offset) {
                $usable = intdiv($offset + strlen($text), 3) * 3 - $offset;
                $encoded = base64_encode(str_repeat('x', $offset).substr($text, 0, $usable));
                $forms["{$label}, base64 at offset {$offset}"] = $offset === 0 ? $encoded : substr($encoded, 4);
            }
        }

        return $forms;
    }

    private function resetClusters(): void
    {
        self::$production->assertOurs();
        self::$local->assertOurs();
        self::$production->wipe();
        self::$local->wipe();

        $this->loadSide(self::$production, self::SOURCE_DB, 'fixture.sql', self::productionPassword(...));
        $this->loadSide(self::$local, self::LOCAL_DB, 'fixture-local.sql', self::localPassword(...));

        self::$production->sql(sprintf(
            'CREATE ROLE %1$s LOGIN BYPASSRLS PASSWORD %2$s; GRANT pg_read_all_data TO %1$s;',
            self::SOURCE_USER,
            PgCluster::quoteLiteral(self::SOURCE_PASSWORD),
        ));
    }

    /** @param  callable(string): string  $password */
    private function loadSide(PgCluster $cluster, string $db, string $fixture, callable $password): void
    {
        $sql = (string) file_get_contents(__DIR__.'/support/fixture-roles.sql');
        foreach (self::APP_ROLES as $role) {
            $sql .= "ALTER ROLE {$role} PASSWORD ".PgCluster::quoteLiteral($password($role)).";\n";
        }
        $cluster->sql($sql."CREATE DATABASE {$db} OWNER app_owner TEMPLATE template0 ENCODING 'UTF8';\n");
        $cluster->sql((string) file_get_contents(__DIR__.'/support/'.$fixture), $db);
    }

    private function writeScript(string $path, string $contents): void
    {
        file_put_contents($path, $contents);
        chmod($path, 0700);
    }

    /** @param  array{0: string|false, 1: mixed, 2: mixed}  $saved */
    private function restoreEnv(string $name, array $saved): void
    {
        putenv($saved[0] === false ? $name : "{$name}={$saved[0]}");
        if ($saved[1] === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $saved[1];
        }
        if ($saved[2] === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $saved[2];
        }
    }
}
