<?php

namespace Mox3\Utils\DbSync\Postgres;

use Symfony\Component\Process\Process;

/** Runs Postgres clients (and ssh) without a shell, a timeout or any inherited PG* variable. */
final class PgRunner
{
    private const STOP_SECONDS = 5.0;

    private bool $interrupted = false;

    private int $shields = 0;

    /**
     * @param  list<string>  $argv
     * @param  array<string, string>  $env
     * @param  ?callable(string): mixed  $onStdout  gets stdout in chunks, which are then not kept in memory
     *
     * @throws Interrupted
     */
    public function run(array $argv, array $env = [], ?string $stdin = null, ?callable $onStdout = null, bool $throw = true): PgResult
    {
        $this->throwIfInterrupted();

        $stdout = $stderr = '';
        $active = false;
        $discard = false;

        $process = new Process($argv, null, $env + $this->inheritedPgVars(), $stdin, null);
        // Stops Symfony from keeping a copy of the output; the callback still gets it.
        $process->disableOutput();

        try {
            $this->start($process, function (string $type, string $chunk) use (&$stdout, &$stderr, &$active, &$discard, $onStdout): void {
                $active = true;
                if ($discard) {
                    return;
                }
                if ($type === Process::ERR) {
                    $stderr .= $chunk;
                } elseif ($onStdout !== null) {
                    $onStdout($chunk);
                } else {
                    $stdout .= $chunk;
                }
            });

            // Polling, not wait(): interrupt() only sets a flag, so a signal handler never re-enters Process.
            while ($process->isRunning()) {
                $this->throwIfInterrupted();
                if (! $active) {
                    usleep(2000);
                }
                $active = false;
            }
        } finally {
            $discard = true;
            $process->stop(self::STOP_SECONDS);
        }

        $this->throwIfInterrupted();

        $result = new PgResult($process->getExitCode() ?? -1, $stdout, $stderr);

        if ($throw && ! $result->ok()) {
            throw new \RuntimeException(trim($stderr) !== ''
                ? trim($stderr)
                : sprintf('%s exited with code %d.', basename($argv[0]), $result->exitCode));
        }

        return $result;
    }

    /** Safe to call from a signal handler: run() sees the flag and stops its process. */
    public function interrupt(): void
    {
        $this->interrupted = true;
    }

    /**
     * Run cleanup that must finish even after interrupt().
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function shielded(callable $callback): mixed
    {
        $this->shields++;

        try {
            return $callback();
        } finally {
            $this->shields--;
        }
    }

    public function interrupted(): bool
    {
        return $this->interrupted;
    }

    /** @throws Interrupted */
    public function throwIfInterrupted(): void
    {
        if ($this->interrupted && $this->shields === 0) {
            throw new Interrupted;
        }
    }

    /** A terminal sends Ctrl-C to child processes too, so shielded ones start with SIGINT blocked. */
    private function start(Process $process, callable $callback): void
    {
        if ($this->shields === 0 || ! function_exists('pcntl_sigprocmask')) {
            $process->start($callback);

            return;
        }

        $mask = [];
        pcntl_sigprocmask(SIG_BLOCK, [SIGINT], $mask);

        try {
            $process->start($callback);
        } finally {
            pcntl_sigprocmask(SIG_SETMASK, $mask);
        }
    }

    /** @return array<string, false> */
    private function inheritedPgVars(): array
    {
        $names = array_filter(
            array_map('strval', array_keys(getenv() + $_ENV + $_SERVER)),
            static fn (string $name): bool => str_starts_with($name, 'PG'),
        );

        return array_fill_keys($names, false);
    }
}
