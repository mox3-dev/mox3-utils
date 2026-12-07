<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\PgCommands;
use Mox3\Utils\DbSync\Postgres\PgEndpoint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Runs the remote scripts with the local bash against fake Postgres clients. */
class RemoteScriptTest extends TestCase
{
    private const PASSWORD = 'sentinel:pass\\word \'"$(id)';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mox3test_'.bin2hex(random_bytes(6));
        foreach (['', '/bin', '/tmp', '/rec'] as $sub) {
            mkdir($this->dir.$sub, 0700);
        }

        foreach (['psql', 'pg_dump'] as $name) {
            $this->fake($name, <<<'SH'
                env >"$REC/env"
                printf '%s\n' "$@" >"$REC/args"
                if [ -n "$PGPASSFILE" ]; then
                  cat "$PGPASSFILE" >"$REC/pgpass"
                  ls -ln "$PGPASSFILE" >"$REC/mode"
                  ls -lnd "$(dirname "$PGPASSFILE")" >"$REC/dirmode"
                fi
                cat >"$REC/stdin"
                echo "$$" >"$REC/pid.tmp" && mv "$REC/pid.tmp" "$REC/pid"
                [ -z "$FAKE_SLEEP" ] || exec sleep 30
                echo "out from $(basename "$0")"
                echo "err from client" >&2
                exit "${FAKE_EXIT:-0}"
                SH);
        }

        // Every other program the script starts, recorded and passed on.
        foreach (['base64', 'mktemp', 'rm'] as $name) {
            $real = trim((string) shell_exec('command -v '.$name));
            $this->fake($name, "exec '{$real}' \"\$@\"");
        }
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->dir]))->run();
    }

    private function fake(string $name, string $body): void
    {
        $path = "{$this->dir}/bin/{$name}";
        file_put_contents($path, "#!/bin/sh\nprintf '%s\\n' \"\$0 \$*\" >>\"\$REC/argv\"\n{$body}\n");
        chmod($path, 0755);
    }

    public static function bashes(): array
    {
        $found = array_filter(['/bin/bash', '/usr/local/bin/bash', '/opt/homebrew/bin/bash'], 'is_executable');

        return array_combine($found, array_map(fn (string $b): array => [$b], $found));
    }

    private function process(string $bash, string $script, array $env = []): Process
    {
        return new Process([$bash, '-s'], null, $env + [
            'PATH' => $this->dir.'/bin:/usr/bin:/bin',
            'TMPDIR' => $this->dir.'/tmp',
            'REC' => $this->dir.'/rec',
        ], $script, 20);
    }

    private function endpoint(): PgEndpoint
    {
        return new PgEndpoint('db host', 5433, "o'brien", self::PASSWORD, 'app $db', 'require', '/c', '/k', '/r');
    }

    private function dumpScript(): string
    {
        return PgCommands::remoteScript($this->endpoint(), true, PgCommands::dumpArgs('pg_dump', false));
    }

    private function rec(string $name): string
    {
        return (string) @file_get_contents("{$this->dir}/rec/{$name}");
    }

    private function assertClean(): void
    {
        $this->assertSame([], array_values(array_diff(scandir($this->dir.'/tmp'), ['.', '..'])), 'temp dir left behind');
    }

    #[DataProvider('bashes')]
    public function test_dump_runs_with_the_right_settings_and_cleans_up(string $bash): void
    {
        $p = $this->process($bash, $this->dumpScript(), ['PGHOSTADDR' => '6.6.6.6', 'PGSERVICE' => 'other', 'PGPASSWORD' => 'stray']);
        $p->run();

        $this->assertSame([0, "out from pg_dump\n", "err from client\n"], [$p->getExitCode(), $p->getOutput(), $p->getErrorOutput()]);
        $this->assertSame("-w\n-Fc\n--no-subscriptions\n--lock-wait-timeout=30000\n", $this->rec('args'));
        $this->assertSame('', $this->rec('stdin'));
        $this->assertSame("*:*:*:*:sentinel\\:pass\\\\word '\"\$(id)\n", $this->rec('pgpass'));
        $this->assertStringStartsWith('-rw-------', $this->rec('mode'));
        $this->assertStringStartsWith('drwx------', $this->rec('dirmode'));

        preg_match_all('/^(PG\w+)=(.*)$/m', $this->rec('env'), $m);
        $env = array_combine($m[1], $m[2]);
        $this->assertStringStartsWith($this->dir.'/tmp/', $env['PGPASSFILE']);
        unset($env['PGPASSFILE']);
        ksort($env);
        $this->assertSame([
            'PGAPPNAME' => 'mox3-utils',
            'PGCLIENTENCODING' => 'UTF8',
            'PGCONNECT_TIMEOUT' => '10',
            'PGDATABASE' => 'app $db',
            'PGHOST' => 'db host',
            'PGOPTIONS' => '-c default_transaction_read_only=on',
            'PGPORT' => '5433',
            'PGSSLMODE' => 'require',
            'PGUSER' => "o'brien",
        ], $env);
        $this->assertClean();
    }

    #[DataProvider('bashes')]
    public function test_password_is_on_no_command_line_and_not_in_the_environment(string $bash): void
    {
        $this->process($bash, $this->dumpScript())->mustRun();

        $seen = $this->rec('argv').$this->rec('env').implode(' ', PgCommands::sshArgs('me@host'));
        $this->assertStringContainsString('pg_dump', $seen);
        $this->assertStringContainsString('base64', $seen);
        $this->assertStringContainsString('mktemp', $seen);
        $line = '*:*:*:*:sentinel\\:pass\\\\word \'"$(id)'."\n";
        foreach ([self::PASSWORD, 'sentinel', base64_encode(self::PASSWORD), base64_encode($line)] as $secret) {
            $this->assertStringNotContainsString($secret, $seen);
        }
    }

    #[DataProvider('bashes')]
    public function test_sql_arrives_intact(string $bash): void
    {
        $sql = "SELECT 'it''s \"quoted\" \$HOME `id` \\\\ %s', \$\$body\$\$;\n\n-- ünïcode 日本\nSELECT 2;\n".str_repeat("SELECT 'x';\n", 30000);
        $p = $this->process($bash, PgCommands::remoteScript($this->endpoint(), false, PgCommands::psqlArgs('psql'), $sql));
        $p->mustRun();

        $this->assertSame(md5("SET search_path = pg_catalog;\n".$sql), md5($this->rec('stdin')));
        $this->assertSame("-X\n-w\n-q\n-A\n-t\n-v\nON_ERROR_STOP=1\n", $this->rec('args'));
        $this->assertStringNotContainsString('PGOPTIONS', $this->rec('env'));
        $this->assertClean();
    }

    #[DataProvider('bashes')]
    public function test_command_arguments_survive(string $bash): void
    {
        $this->process($bash, PgCommands::remoteScript($this->endpoint(), true, ['psql', 'a b', "q'\"", '$(id)', '*', '']))->mustRun();

        $this->assertSame("a b\nq'\"\n\$(id)\n*\n\n", $this->rec('args'));
    }

    #[DataProvider('bashes')]
    public function test_failure_passes_the_exit_code_and_cleans_up(string $bash): void
    {
        foreach ([[$this->dumpScript(), 1], [PgCommands::remoteScript($this->endpoint(), true, PgCommands::psqlArgs('psql'), 'SELECT 1'), 3]] as [$script, $code]) {
            $p = $this->process($bash, $script, ['FAKE_EXIT' => (string) $code]);
            $p->run();
            $this->assertSame($code, $p->getExitCode());
            $this->assertClean();
        }
    }

    #[DataProvider('bashes')]
    public function test_missing_client_is_127_and_cleans_up(string $bash): void
    {
        $p = $this->process($bash, PgCommands::remoteScript($this->endpoint(), true, ['no_such_client']));
        $p->run();

        $this->assertSame(127, $p->getExitCode());
        $this->assertClean();
    }

    #[DataProvider('signals')]
    public function test_a_signal_stops_the_client_and_cleans_up(string $bash, int $signal, int $code, ?string $sql): void
    {
        $command = $sql === null ? PgCommands::dumpArgs('pg_dump', false) : PgCommands::psqlArgs('psql');
        $p = $this->process($bash, PgCommands::remoteScript($this->endpoint(), true, $command, $sql), ['FAKE_SLEEP' => '1']);
        $p->start();
        $deadline = microtime(true) + 10;
        while (! is_file($this->dir.'/rec/pid') && microtime(true) < $deadline) {
            usleep(10000);
        }
        $this->assertNotSame('', $this->rec('pgpass'));
        usleep(100000);

        $start = microtime(true);
        $p->signal($signal);
        while ($p->isRunning() && microtime(true) - $start < 10) {
            usleep(10000);
        }

        $this->assertLessThan(5, microtime(true) - $start);
        $this->assertSame($code, $p->getExitCode());
        $this->assertFalse(posix_kill((int) $this->rec('pid'), 0), 'client still running');
        $this->assertClean();
    }

    public static function signals(): array
    {
        $cases = [];
        foreach (array_keys(self::bashes()) as $bash) {
            foreach ([null, 'SELECT 1;'] as $sql) {
                $kind = $sql === null ? 'dump' : 'sql';
                $cases["{$bash} HUP {$kind}"] = [$bash, 1, 129, $sql];
                $cases["{$bash} INT {$kind}"] = [$bash, 2, 130, $sql];
                $cases["{$bash} TERM {$kind}"] = [$bash, 15, 143, $sql];
            }
        }

        return $cases;
    }

    #[DataProvider('bashes')]
    public function test_a_truncated_script_runs_nothing(string $bash): void
    {
        $script = PgCommands::remoteScript($this->endpoint(), true, PgCommands::psqlArgs('psql'), 'SELECT 1;');
        $length = strlen($script);
        $cuts = [...range(0, $length - 2, 29), ...range($length - 14, $length - 2)];

        foreach ($cuts as $cut) {
            $this->process($bash, substr($script, 0, $cut))->run();
            $this->assertSame('', $this->rec('argv'), "cut at {$cut} of {$length}");
            $this->assertClean();
        }
    }

    #[DataProvider('bashes')]
    public function test_version_probe(string $bash): void
    {
        $p = $this->process($bash, PgCommands::remoteVersionScript());
        $p->mustRun();
        $this->assertSame("out from pg_dump\nout from psql\n", $p->getOutput());

        unlink($this->dir.'/bin/pg_dump');
        $p = $this->process($bash, PgCommands::remoteVersionScript(), ['PATH' => $this->dir.'/bin:/bin']);
        $p->run();
        $this->assertSame(127, $p->getExitCode());
    }
}
