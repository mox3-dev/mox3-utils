<?php

namespace Mox3\WpSync;

use RuntimeException;

final class Interrupted extends RuntimeException {}

/**
 * Runs programs without a shell. Each one gets its own session, so Ctrl-C reaches
 * only this process, which then decides: stop the program, or finish a restore.
 */
final class Shell
{
    private bool $interrupted = false;

    private bool $shielded = false;

    /** @var ?resource */
    private $running = null;

    public function __construct()
    {
        foreach (['pcntl_async_signals', 'pcntl_signal', 'pcntl_exec', 'posix_setsid', 'posix_kill', 'posix_isatty'] as $function) {
            if (! function_exists($function)) {
                throw new RuntimeException("PHP's {$function}() is required.");
            }
        }

        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP, SIGQUIT] as $signal) {
            // No restart: Ctrl-C has to end a wait at the confirmation prompt.
            pcntl_signal($signal, function (): void {
                $this->interrupted = true;
            }, false);
        }
    }

    /** From here on, signals no longer stop programs. Used for the restore. */
    public function shield(): void
    {
        $this->shielded = true;
    }

    /** Ends a program left behind by an exit in the middle of run(). */
    public function stop(): void
    {
        while (is_resource($this->running) && ($status = proc_get_status($this->running))['running']) {
            posix_kill(-$status['pid'], SIGKILL);
            posix_kill($status['pid'], SIGKILL);
            usleep(20000);
        }
        $this->running = null;
    }

    public function checkInterrupt(): void
    {
        if ($this->interrupted && ! $this->shielded) {
            throw new Interrupted('Interrupted.');
        }
    }

    /**
     * @param  list<string>  $argv
     * @param  ?string  $stdin  file to read, or null for nothing
     * @param  ?string  $stdout  new file to create (0600), or null to return the output
     * @param  ?array<string, string>  $env
     * @return array{code: int, out: string, err: string}
     */
    public function run(array $argv, ?string $stdin = null, ?string $stdout = null, ?array $env = null, ?string $cwd = null): array
    {
        $this->checkInterrupt();

        $argv[0] = self::find($argv[0]);
        $in = fopen($stdin ?? '/dev/null', 'r');
        $out = $stdout === null ? tmpfile() : self::create($stdout);
        $err = tmpfile();
        if (! $in || ! $out || ! $err) {
            throw new RuntimeException('Could not open files for '.basename($argv[0]).'.');
        }

        $own = 'posix_setsid(); pcntl_exec($argv[1], array_slice($argv, 2)); exit(127);';
        $process = proc_open([PHP_BINARY, '-r', $own, '--', ...$argv], [$in, $out, $err], $pipes, $cwd, $env);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start '.basename($argv[0]).'.');
        }

        $this->running = $process;
        $stopAt = null;
        while (($status = proc_get_status($process))['running']) {
            if ($this->interrupted && ! $this->shielded) {
                $stopAt ??= microtime(true) + 5;
                $signal = microtime(true) < $stopAt ? SIGTERM : SIGKILL;
                // Both: the program may not have its own session yet.
                posix_kill(-$status['pid'], $signal);
                posix_kill($status['pid'], $signal);
            }
            usleep(20000);
        }
        $this->running = null;
        proc_close($process);
        $this->checkInterrupt();

        rewind($err);
        $output = '';
        if ($stdout === null) {
            rewind($out);
            $output = (string) stream_get_contents($out);
        }

        return [
            'code' => $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'],
            'out' => $output,
            'err' => trim((string) stream_get_contents($err)),
        ];
    }

    /** @return resource */
    public static function create(string $path)
    {
        $old = umask(0077);
        $handle = fopen($path, 'x');
        umask($old);
        if (! $handle) {
            throw new RuntimeException("Could not create {$path}.");
        }

        return $handle;
    }

    private static function find(string $program): string
    {
        if (str_contains($program, '/')) {
            return $program;
        }
        foreach (explode(':', (string) getenv('PATH')) as $dir) {
            if ($dir !== '' && is_file("{$dir}/{$program}") && is_executable("{$dir}/{$program}")) {
                return "{$dir}/{$program}";
            }
        }

        throw new RuntimeException("{$program} was not found.");
    }
}
