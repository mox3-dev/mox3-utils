<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\Interrupted;
use Mox3\Utils\DbSync\Postgres\PgRunner;
use PHPUnit\Framework\TestCase;

class PgRunnerTest extends TestCase
{
    public function test_returns_exit_code_and_both_streams(): void
    {
        $r = (new PgRunner)->run(['sh', '-c', 'cat; echo err >&2; exit 3'], [], "in\n", null, false);

        $this->assertSame([3, "in\n", "err\n", false], [$r->exitCode, $r->stdout, $r->stderr, $r->ok()]);
    }

    public function test_no_stdin_means_end_of_file(): void
    {
        $this->assertSame('', (new PgRunner)->run(['cat'])->stdout);
    }

    public function test_failure_shows_stderr_only(): void
    {
        try {
            (new PgRunner)->run(['sh', '-c', 'echo row-data; echo broken >&2; exit 1', 'argument']);
            $this->fail('did not throw');
        } catch (\RuntimeException $e) {
            $this->assertSame('broken', $e->getMessage());
        }
    }

    public function test_failure_without_stderr_names_program_and_code(): void
    {
        $this->expectExceptionMessage('sh exited with code 7.');
        (new PgRunner)->run(['/bin/sh', '-c', 'exit 7']);
    }

    public function test_a_child_killed_by_a_signal_is_a_failure(): void
    {
        $this->assertFalse((new PgRunner)->run(['sh', '-c', 'kill -KILL $$'], [], null, null, false)->ok());
    }

    public function test_strips_inherited_pg_variables_and_keeps_its_own(): void
    {
        putenv('PGHOSTADDR=1.2.3.4');
        putenv('PGSERVICE=prod');
        $_SERVER['PGSERVICE'] = 'prod';
        $_ENV['PGPASSWORD'] = 'x';
        $_SERVER['PGOPTIONS'] = 'x';
        putenv('PGUSER=inherited');
        $_ENV['PGUSER'] = $_SERVER['PGUSER'] = 'inherited';

        try {
            $out = (new PgRunner)->run(['env'], ['PGUSER' => 'mine'])->stdout;
        } finally {
            foreach (['PGHOSTADDR', 'PGSERVICE', 'PGPASSWORD', 'PGOPTIONS', 'PGUSER'] as $name) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            }
        }

        preg_match_all('/^PG.*$/m', $out, $m);
        $this->assertSame(['PGUSER=mine'], $m[0]);
        $this->assertMatchesRegularExpression('/^PATH=/m', $out);
    }

    public function test_streams_stdout_without_keeping_it(): void
    {
        $bytes = 0;
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $r = (new PgRunner)->run(
            ['sh', '-c', 'for i in $(seq 64); do head -c 1048576 /dev/zero; sleep 0.005; done; echo note >&2'], [], null,
            function (string $chunk) use (&$bytes): void { $bytes += strlen($chunk); },
        );

        $this->assertSame(67108864, $bytes);
        $this->assertSame(['', "note\n"], [$r->stdout, $r->stderr]);
        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function test_large_stdin_arrives_whole(): void
    {
        $in = str_repeat("0123456789abcde\n", 100000);

        $this->assertSame(md5($in), md5((new PgRunner)->run(['cat'], [], $in)->stdout));
    }

    public function test_an_exception_from_the_callback_stops_the_process(): void
    {
        $pid = null;

        try {
            (new PgRunner)->run(['sh', '-c', 'echo $$; exec sleep 30'], [], null, function (string $chunk) use (&$pid): void {
                $pid = (int) $chunk;
                throw new \DomainException('disk full');
            });
            $this->fail('did not throw');
        } catch (\DomainException $e) {
            $this->assertSame('disk full', $e->getMessage());
        }

        $this->assertFalse(posix_kill($pid, 0));
    }

    public function test_a_signal_handler_can_interrupt_a_running_process(): void
    {
        $runner = new PgRunner;
        $pid = null;
        $async = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, fn () => $runner->interrupt());
        pcntl_alarm(1);
        $start = microtime(true);

        try {
            $runner->run(['sh', '-c', 'echo $$; exec sleep 30'], [], null, function (string $chunk) use (&$pid): void { $pid = (int) $chunk; });
            $this->fail('not interrupted');
        } catch (Interrupted) {
            $this->assertLessThan(5, microtime(true) - $start);
            $this->assertFalse(posix_kill($pid, 0));
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($async);
        }
    }

    public function test_after_an_interrupt_nothing_runs_except_shielded_cleanup(): void
    {
        $runner = new PgRunner;
        $runner->interrupt();

        $this->assertSame("ok\n", $runner->shielded(fn () => $runner->shielded(fn () => null) ?? $runner->run(['echo', 'ok'])->stdout));

        $this->expectException(Interrupted::class);
        $runner->run(['echo', 'no']);
    }

    public function test_an_interrupt_during_shielded_work_takes_effect_afterwards(): void
    {
        $runner = new PgRunner;
        $out = $runner->shielded(fn () => $runner->run(['sh', '-c', 'echo a; sleep 0.2; kill -INT $$; echo b'], [], null, null)->stdout);
        $this->assertSame("a\nb\n", $out, 'Ctrl-C reached a shielded child');

        $seen = '';
        $runner->shielded(function () use ($runner, &$seen): void {
            $runner->run(['sh', '-c', 'echo a; sleep 0.2; echo b'], [], null, function (string $chunk) use ($runner, &$seen): void {
                $runner->interrupt();
                $seen .= $chunk;
            });
        });
        $this->assertSame("a\nb\n", $seen);

        $this->expectException(Interrupted::class);
        $runner->run(['true']);
    }
}
