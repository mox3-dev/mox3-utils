<?php

namespace Mox3\Utils\Tests\E2E;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\Postgres\ConnectionConfig;
use Mox3\Utils\DbSync\Postgres\DumpFile;
use Mox3\Utils\DbSync\Postgres\Interrupted;
use Mox3\Utils\DbSync\Postgres\PgBinaries;
use Mox3\Utils\DbSync\Postgres\PgCommands;
use Mox3\Utils\DbSync\Postgres\PgEndpoint;
use Mox3\Utils\DbSync\Postgres\PgPassFile;
use Mox3\Utils\DbSync\Postgres\PgResult;
use Mox3\Utils\DbSync\Postgres\PgRunner;
use Mox3\Utils\DbSync\Postgres\SourceClient;
use Mox3\Utils\DbSync\Postgres\Tunnel;
use PHPUnit\Framework\Attributes\DataProvider;

class DumpTest extends E2ETestCase
{
    private const SSH = 'deploy@db.example.com';

    protected function setUp(): void
    {
        parent::setUp();

        // Row level security that binds even the owner, and enough data that the file is mostly rows.
        $this->sourceSql(<<<'SQL'
            SET ROLE app_owner;
            CREATE TABLE billing.forced (id int PRIMARY KEY);
            INSERT INTO billing.forced SELECT generate_series(1, 7);
            ALTER TABLE billing.forced ENABLE ROW LEVEL SECURITY, FORCE ROW LEVEL SECURITY;
            CREATE TABLE inventory.bulk (id int PRIMARY KEY, body text NOT NULL);
            INSERT INTO inventory.bulk SELECT g, sha512(g::text::bytea)::text FROM generate_series(1, 6000) g;
            SQL);
    }

    /** @return array<string, array{0: string}> */
    public static function modes(): array
    {
        return ['direct' => ['direct'], 'ssh' => ['ssh'], 'tunnel' => ['tunnel']];
    }

    /** @return array<string, array{0: string}> */
    public static function localAndSsh(): array
    {
        return ['direct' => ['direct'], 'ssh' => ['ssh']];
    }

    #[DataProvider('modes')]
    public function test_every_mode_dumps_everything(string $mode): void
    {
        [$bin, $psLog] = $this->makePsWrappers();
        $sshLog = $this->installSshShim($bin);
        $port = $this->useMode($mode);
        $file = $this->newFile();
        $runner = new PgRunner;

        $tunnel = $mode === 'tunnel' ? Tunnel::open($this->access()) : null;
        try {
            $this->client($runner)->dump($file, false, $mode === 'ssh' ? '/nonexistent/pg_dump' : "{$bin}/pg_dump");
        } finally {
            $tunnel?->close();
        }
        DumpFile::verify($runner, "{$bin}/pg_restore", $file);

        clearstatcache();
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertMatchesRegularExpression('/pg_dump -w -Fc/', (string) file_get_contents($psLog));
        $this->assertPsLogClean($psLog, [self::SOURCE_PASSWORD]);
        $this->assertFileHasNoSecrets($sshLog, [self::SOURCE_PASSWORD]);
        $this->assertSame([], glob($this->remoteTmpDir().'/*'));
        $this->assertSame($mode === 'direct', trim((string) file_get_contents($sshLog)) === '');
        $this->assertFalse(@fsockopen('127.0.0.1', $port, $errno, $error, 1), 'The tunnel port still listens.');

        self::$local->sql('CREATE DATABASE dump_check TEMPLATE template0');
        $this->restore($file, 'dump_check');
        $counts = $this->rowCounts(self::$production, self::SOURCE_DB);
        $this->assertContains('app.documents|4', $counts);
        $this->assertContains('billing.private_notes|2', $counts);
        $this->assertContains('billing.forced|7', $counts);
        $this->assertSame($counts, $this->rowCounts(self::$local, 'dump_check'));
        $this->assertSame($this->schemas(self::$production, self::SOURCE_DB), $this->schemas(self::$local, 'dump_check'));
        $this->assertCount(7, $this->schemas(self::$local, 'dump_check'));
        $this->assertLocalUntouched();
    }

    #[DataProvider('localAndSsh')]
    public function test_a_truncated_file_is_rejected_although_list_accepts_it(string $mode): void
    {
        $this->installSshShim();
        $this->useMode($mode);
        $file = $this->newFile();
        $runner = new PgRunner;
        $this->client($runner)->dump($file, false, $this->bin('pg_dump'));
        DumpFile::verify($runner, $this->bin('pg_restore'), $file);
        $whole = (string) file_get_contents($file);
        $size = strlen($whole);

        foreach ([intdiv($size, 2), $size - 1000, $size - 10, $size - 1] as $length) {
            file_put_contents($file, substr($whole, 0, $length));

            $list = $runner->run([$this->bin('pg_restore'), '--list', $file], throw: false);
            $this->assertTrue($list->ok(), "--list noticed {$length} of {$size} bytes: {$list->stderr}");
            try {
                DumpFile::verify($runner, $this->bin('pg_restore'), $file);
                $this->fail("verify() accepted {$length} of {$size} bytes.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('damaged or incomplete', $e->getMessage());
            }
        }
    }

    /** pg_dump warns about circular foreign keys under --data-only and exits 0. */
    #[DataProvider('localAndSsh')]
    public function test_data_only_with_a_pg_dump_warning(string $mode): void
    {
        $this->sourceSql(<<<'SQL'
            SET ROLE app_owner;
            CREATE TABLE app.a (id int PRIMARY KEY, b int);
            CREATE TABLE app.b (id int PRIMARY KEY, a int REFERENCES app.a (id));
            ALTER TABLE app.a ADD FOREIGN KEY (b) REFERENCES app.b (id);
            SQL);
        $passFile = PgPassFile::create(self::SOURCE_PASSWORD);
        $plain = (new PgRunner)->run(
            PgCommands::dumpArgs($this->bin('pg_dump'), true, $this->workDir.'/plain.dump'),
            PgCommands::env(PgEndpoint::fromAccess($this->access()), $passFile->path(), true),
        );
        $this->assertStringContainsString('circular foreign-key', $plain->stderr);

        $this->installSshShim();
        $this->useMode($mode);
        $file = $this->newFile();
        $runner = new PgRunner;
        $this->client($runner)->dump($file, true, $this->bin('pg_dump'));
        DumpFile::verify($runner, $this->bin('pg_restore'), $file);

        $list = $runner->run([$this->bin('pg_restore'), '--list', $file])->stdout;
        $this->assertStringContainsString('TABLE DATA billing private_notes', $list);
        $this->assertDoesNotMatchRegularExpression('/^\d+; \d+ \d+ (SCHEMA|TABLE (?!DATA)|FUNCTION|ACL|POLICY) /m', $list);
    }

    #[DataProvider('localAndSsh')]
    public function test_a_failure_part_way_removes_the_file(string $mode): void
    {
        $bin = $this->fakePgDump('exit_code=1');
        $this->installSshShim($bin);
        $this->useMode($mode);
        $file = $this->newFile();

        try {
            $this->client()->dump($file, false, "{$bin}/pg_dump");
            $this->fail('No error.');
        } catch (\RuntimeException $e) {
            $this->assertSame('pg_dump: error: connection lost', $e->getMessage());
        }

        $this->assertFileExists($this->workDir.'/wrote');
        $this->assertFileDoesNotExist($file);
        $this->assertSame([], glob($this->remoteTmpDir().'/*'));
    }

    #[DataProvider('localAndSsh')]
    public function test_an_interrupt_removes_the_file(string $mode): void
    {
        $bin = $this->fakePgDump('hang=1');
        $this->installSshShim($bin);
        $this->useMode($mode);
        $file = $this->newFile();
        $runner = new PgRunner;

        $async = pcntl_async_signals(true);
        $partial = 0;
        pcntl_signal(SIGALRM, function () use ($runner, $file, &$partial): void {
            clearstatcache();
            $partial = is_file($file) ? (int) filesize($file) : 0;
            if ($partial === 0) {
                pcntl_alarm(1);

                return;
            }
            $runner->interrupt();
        });
        pcntl_alarm(1);

        try {
            $this->client($runner)->dump($file, false, "{$bin}/pg_dump");
            $this->fail('No error.');
        } catch (Interrupted) {
            $this->assertGreaterThan(0, $partial);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }

        $this->assertFileDoesNotExist($file);
        $this->assertSame([], glob($this->remoteTmpDir().'/*'));
        $pid = (int) file_get_contents($this->workDir.'/wrote');
        $this->assertFalse(posix_kill($pid, 0), 'pg_dump is still running.');
    }

    /** With --enable-row-security pg_dump would succeed here and write only the visible rows. */
    #[DataProvider('localAndSsh')]
    public function test_without_bypassrls_pg_dump_fails_instead_of_dumping_a_subset(string $mode): void
    {
        self::$production->sql('ALTER ROLE '.self::SOURCE_USER.' NOBYPASSRLS');
        $this->installSshShim();
        $this->useMode($mode);
        $file = $this->newFile();

        try {
            $this->client()->dump($file, false, $this->bin('pg_dump'));
            $this->fail('No error.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('row-level security', $e->getMessage());
        }
        $this->assertFileDoesNotExist($file);
        $this->assertSame([], glob($this->remoteTmpDir().'/*'));
    }

    public function test_an_occupied_tunnel_port_refuses_before_ssh_runs(): void
    {
        $sshLog = $this->installSshShim();
        $port = $this->useMode('tunnel');
        $other = stream_socket_server("tcp://127.0.0.1:{$port}");

        try {
            Tunnel::open($this->access());
            $this->fail('No error.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("port {$port} is already in use", $e->getMessage());
            $this->assertStringContainsString('wrong server', $e->getMessage());
        } finally {
            fclose($other);
        }
        $this->assertSame('', file_get_contents($sshLog));
    }

    /** @return int the tunnel's local port */
    private function useMode(string $mode): int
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

    private function access(): AccessSettings
    {
        return AccessSettings::fromConnection('production', ConnectionConfig::parse(config('database.connections.production')), env(...));
    }

    private function client(PgRunner $runner = new PgRunner): SourceClient
    {
        return new SourceClient($this->access(), new PgBinaries(self::$local->binDir, $runner), $runner);
    }

    private function newFile(): string
    {
        return DumpFile::create($this->workDir.'/dumps', self::SOURCE_DB);
    }

    private function bin(string $name): string
    {
        return self::$local->binDir.'/'.$name;
    }

    /** A pg_dump that writes part of a dump (to -f or stdout), then fails or hangs. */
    private function fakePgDump(string $setting): string
    {
        $dir = $this->workDir.'/fake';
        mkdir($dir, 0700);
        file_put_contents("{$dir}/pg_dump", strtr(<<<'BASH'
            #!/bin/bash
            @SETTING@
            out=/dev/stdout
            while [ $# -gt 0 ]; do [ "$1" = -f ] && out="$2"; shift; done
            if [ "$out" = /dev/stdout ]; then head -c 100000 /dev/zero; else head -c 100000 /dev/zero > "$out"; fi
            echo $$ > @MARK@
            [ -n "$hang" ] && exec sleep 60
            echo 'pg_dump: error: connection lost' >&2
            exit "$exit_code"

            BASH, ['@SETTING@' => $setting, '@MARK@' => escapeshellarg($this->workDir.'/wrote')]));
        chmod("{$dir}/pg_dump", 0700);

        return $dir;
    }

    private function restore(string $file, string $database): PgResult
    {
        $passFile = PgPassFile::create(self::$local->password);
        $endpoint = new PgEndpoint('127.0.0.1', self::$local->port(), self::$local->superuser, self::$local->password, $database, 'disable');

        return (new PgRunner)->run(
            PgCommands::restoreArgs($this->bin('pg_restore'), $file, $database),
            PgCommands::env($endpoint, $passFile->path(), false),
        );
    }

    /** @return list<string> "schema.table|rows" for every table and materialized view */
    private function rowCounts(PgCluster $cluster, string $database): array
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
    private function schemas(PgCluster $cluster, string $database): array
    {
        return explode("\n", $cluster->sql(
            "SELECT nspname FROM pg_namespace WHERE nspname !~ '^pg_' AND nspname <> 'information_schema' ORDER BY nspname COLLATE \"C\"",
            $database,
        ));
    }
}
