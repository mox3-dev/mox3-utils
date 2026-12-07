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

    protected const SSH = 'deploy@db.example.com';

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

    /** @return int the tunnel's local port */
    protected function useMode(string $mode): int
    {
        $port = PgCluster::freePort();
        $this->setProductionEnv(match ($mode) {
            'direct' => [],
            'ssh' => ['ACCESS' => 'ssh', 'SSH' => self::SSH],
            'tunnel' => [
                'ACCESS' => 'tunnel', 'SSH' => self::SSH,
                'TUNNEL_REMOTE' => '127.0.0.1:'.self::$production->port(), 'TUNNEL_LOCAL_PORT' => $port,
            ],
        });
        if ($mode === 'tunnel') {
            config(['database.connections.production.port' => 1]); // must not be used
        }

        return $port;
    }

    /** @return list<string> "schema.table|rows" for every table and materialized view */
    protected function rowCounts(PgCluster $cluster, string $database): array
    {
        $query = $cluster->sql(<<<'SQL'
            SELECT string_agg(format('SELECT %L, count(*) FROM %I.%I', nspname || '.' || relname, nspname, relname), ' UNION ALL ')
            FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE relkind IN ('r', 'p', 'm') AND nspname !~ '^pg_' AND nspname <> 'information_schema'
            SQL, $database);
        $counts = explode("\n", $cluster->sql($query, $database));
        sort($counts);

        return $counts;
    }

    /** @return list<string> */
    protected function schemas(PgCluster $cluster, string $database): array
    {
        return explode("\n", $cluster->sql(
            "SELECT nspname FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema' ORDER BY nspname COLLATE \"C\"",
            $database,
        ));
    }

    /** Both databases have the same schemas, rows and sequence positions. */
    protected function assertSameDataAsSource(string $database = self::LOCAL_DB): void
    {
        $this->assertSame($this->schemas(self::$production, self::SOURCE_DB), $this->schemas(self::$local, $database));

        $relations = "FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema'";
        foreach ([
            "SELECT string_agg(format('SELECT %L, count(*), md5(string_agg(t::text, chr(10) ORDER BY t::text COLLATE \"C\")) FROM %I.%I t', c.oid::regclass, nspname, relname), ' UNION ALL ' ORDER BY nspname, relname) {$relations} AND relkind IN ('r', 'p', 'm')",
            "SELECT string_agg(format('SELECT %L, last_value, is_called FROM %I.%I', c.oid::regclass, nspname, relname), ' UNION ALL ' ORDER BY nspname, relname) {$relations} AND relkind = 'S'",
        ] as $makeQuery) {
            $query = 'SET search_path = pg_catalog; '.$this->sourceSql("SET search_path = pg_catalog; {$makeQuery}");
            $there = $this->sourceSql($query);
            $this->assertGreaterThan(5, substr_count($there, "\n"));
            $this->assertSame($there, self::$local->sql($query, $database));
        }
    }

    /**
     * A bin dir where one client is a bash script. It has the real client as $real; a psql script also has its
     * input as $sql, and runs the real one with: feed "$@".
     */
    protected function wrap(string $binary, string $body): string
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

    /** Each app role has on the local database exactly the rights it has on the source. */
    protected function assertRolesMatchSource(string $database = self::LOCAL_DB): void
    {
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
        $this->assertSame($expected, self::$local->sql($matrix, $database));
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
                $this->assertSame($there, $run(self::$local, $database, self::localPassword($role)), "{$role}: {$sql}");
                str_starts_with($there, 'ok') ? $allowed++ : $denied++;
            }
        }
        $this->assertGreaterThan(20, $allowed);
        $this->assertGreaterThan(15, $denied);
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
