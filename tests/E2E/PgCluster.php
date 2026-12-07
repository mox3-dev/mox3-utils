<?php

namespace Mox3\Utils\Tests\E2E;

use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * A throwaway Postgres cluster: initdb in its own temp dir, TCP on 127.0.0.1
 * only, deleted on stop(). It never talks to a server it did not create.
 */
final class PgCluster
{
    private const DIR_PREFIX = 'mox3pg_';

    /** @var array<string, self> running clusters by dir */
    private static array $live = [];

    /** @var array<string, int> scratch dirs to delete on exit => pid that made them */
    private static array $scratch = [];

    private static bool $cleanupRegistered = false;

    private bool $running = false;

    private function __construct(
        public readonly string $name,
        public readonly string $superuser,
        public readonly string $password,
        public readonly string $binDir,
        public readonly string $dir,
        private readonly int $ownerPid,
        private int $port,
    ) {}

    public static function start(string $name, string $superuser, string $password): self
    {
        $binDir = self::findBinDir();
        $dir = self::tempRoot().'/'.self::DIR_PREFIX.bin2hex(random_bytes(6));
        self::registerCleanup();
        mkdir($dir, 0700);

        $cluster = new self($name, $superuser, $password, $binDir, $dir, getmypid(), 0);
        self::$live[$dir] = $cluster;

        try {
            $cluster->initdb();
            $cluster->boot();
        } catch (Throwable $e) {
            $cluster->stop();
            throw $e;
        }

        return $cluster;
    }

    /** A directory holding the server and the clients (libpq kegs have initdb but no postgres). */
    public static function findBinDir(): string
    {
        $override = getenv('MOX3_PG_BIN');
        if ($override !== false && $override !== '') {
            $candidates = [$override];
        } else {
            $versioned = [
                ...(glob('/opt/homebrew/opt/postgresql@*/bin') ?: []),
                ...(glob('/usr/lib/postgresql/*/bin') ?: []),
            ];
            rsort($versioned, SORT_NATURAL);
            $candidates = [...explode(PATH_SEPARATOR, (string) getenv('PATH')), ...$versioned];
        }

        foreach ($candidates as $dir) {
            if ($dir === '') {
                continue;
            }
            foreach (['initdb', 'postgres', 'pg_ctl', 'psql', 'pg_dump', 'pg_restore'] as $binary) {
                if (! is_executable("{$dir}/{$binary}")) {
                    continue 2;
                }
            }

            return rtrim($dir, '/');
        }

        throw new RuntimeException(
            'No Postgres install found for the E2E tests: need one directory with initdb, postgres, pg_ctl, psql, '
            .'pg_dump and pg_restore. Set MOX3_PG_BIN. Looked in: '.implode(', ', $candidates)
        );
    }

    /** A port nothing listens on right now. Never 5432. */
    public static function freePort(): int
    {
        do {
            $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
            if ($socket === false) {
                throw new RuntimeException("Cannot find a free port: {$error}");
            }
            $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
            fclose($socket);
        } while ($port === 5432);

        return $port;
    }

    public static function tempRoot(): string
    {
        return (string) realpath(sys_get_temp_dir());
    }

    /**
     * Names of every inherited PG* variable.
     *
     * @return list<string>
     */
    public static function inheritedPgEnv(): array
    {
        $names = array_keys(getenv() + $_ENV + $_SERVER);

        return array_values(array_filter($names, static fn ($n): bool => str_starts_with((string) $n, 'PG')));
    }

    public static function quoteLiteral(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    public static function quoteIdent(string $value): string
    {
        return '"'.str_replace('"', '""', $value).'"';
    }

    public function host(): string
    {
        return '127.0.0.1';
    }

    public function port(): int
    {
        return $this->port;
    }

    public function dataDir(): string
    {
        return $this->dir.'/data';
    }

    /** Postmaster pid, null when not running. */
    public function pid(): ?int
    {
        $file = $this->dataDir().'/postmaster.pid';

        return is_file($file) ? (int) strtok((string) file_get_contents($file), "\n") : null;
    }

    /** Run SQL through psql (superuser by default) and return unaligned, tuples-only output. */
    public function sql(string $sql, string $db = 'postgres', ?string $user = null, ?string $pass = null): string
    {
        if (! $this->running) {
            throw new RuntimeException("Cluster [{$this->name}] is not running.");
        }
        if ($user !== null && $pass === null) {
            throw new RuntimeException("sql() as [{$user}] needs a password.");
        }

        $passFile = $this->dir.'/pgpass_'.bin2hex(random_bytes(6));
        touch($passFile);
        chmod($passFile, 0600);
        file_put_contents($passFile, '*:*:*:*:'.strtr($pass ?? $this->password, ['\\' => '\\\\', ':' => '\\:'])."\n");

        try {
            return rtrim($this->process(
                [$this->binDir.'/psql', '-X', '-w', '-q', '-A', '-t', '-v', 'ON_ERROR_STOP=1'],
                [
                    'PGHOST' => $this->host(),
                    'PGPORT' => (string) $this->port,
                    'PGUSER' => $user ?? $this->superuser,
                    'PGDATABASE' => $db,
                    'PGPASSFILE' => $passFile,
                    'PGSSLMODE' => 'disable',
                    'PGCONNECT_TIMEOUT' => '10',
                    'PGCLIENTENCODING' => 'UTF8',
                    'PGAPPNAME' => 'mox3-utils-e2e',
                ],
                $sql,
            ), "\n");
        } finally {
            @unlink($passFile);
        }
    }

    /** Throws unless the server on our port really is the one in our temp dir. */
    public function assertOurs(): void
    {
        $actual = realpath($this->sql('SHOW data_directory'));
        $ours = realpath($this->dataDir());

        if ($actual === false || $ours === false || $actual !== $ours || ! str_starts_with($ours, $this->dir.'/')) {
            throw new RuntimeException("Port {$this->port} is not the [{$this->name}] test cluster. Stopping.");
        }
    }

    /** Drop every database and role a test may have left, back to a fresh initdb. */
    public function wipe(): void
    {
        $this->assertOurs();

        $prepared = $this->lines("SELECT quote_literal(gid) || E'\\t' || database FROM pg_prepared_xacts");
        foreach ($prepared as $line) {
            [$gid, $db] = explode("\t", $line, 2);
            $this->sql("ROLLBACK PREPARED {$gid}", $db);
        }

        $this->sql(
            'SELECT pg_terminate_backend(active_pid, 5000) FROM pg_replication_slots WHERE active_pid IS NOT NULL;'
            .'SELECT pg_drop_replication_slot(slot_name) FROM pg_replication_slots;'
        );

        $databases = $this->lines(
            "SELECT datname FROM pg_database WHERE datname NOT IN ('postgres', 'template0', 'template1')"
        );
        foreach ($databases as $db) {
            $name = self::quoteIdent($db);
            $this->sql("ALTER DATABASE {$name} IS_TEMPLATE false; DROP DATABASE {$name} WITH (FORCE);");
        }

        $roles = $this->lines(
            "SELECT rolname FROM pg_roles WHERE rolname !~ '^pg_' AND rolname <> current_user"
        );
        // Two passes: one role can hold grants made by another.
        $drop = '';
        foreach ($roles as $role) {
            $drop .= 'DROP OWNED BY '.self::quoteIdent($role).";\n";
        }
        foreach ($roles as $role) {
            $drop .= 'DROP ROLE '.self::quoteIdent($role).";\n";
        }
        $this->sql($drop."ALTER ROLE CURRENT_USER RESET ALL;\n");
    }

    /** Stop the server and delete its directory. Safe to call twice. */
    public function stop(): void
    {
        if (getmypid() !== $this->ownerPid) {
            return; // a forked child must not take the parent's cluster down
        }

        $pid = $this->pid();
        if ($pid !== null) {
            try {
                $this->process([$this->binDir.'/pg_ctl', 'stop', '-D', $this->dataDir(), '-m', 'immediate', '-w', '-t', '30']);
            } catch (Throwable $e) {
                if ($this->pid() !== null && function_exists('posix_kill') && posix_kill($pid, 0)) {
                    fwrite(STDERR, "Could not stop test cluster [{$this->name}] (pid {$pid}): {$e->getMessage()}\n");

                    return; // keep the dir: it is the only handle on that process
                }
            }
        }

        $this->running = false;
        self::deleteTree($this->dir);
        // Last: a signal during the delete must still find this cluster and finish the job.
        unset(self::$live[$this->dir]);
    }

    public static function stopAll(): void
    {
        foreach (self::$live as $cluster) {
            $cluster->stop();
        }
        foreach (self::$scratch as $dir => $pid) {
            if ($pid === getmypid()) {
                self::deleteTree($dir);
            }
        }
    }

    /** A temp dir that is gone after this process, however it ends. */
    public static function scratchDir(string $prefix): string
    {
        self::registerCleanup();
        $dir = self::tempRoot().'/mox3'.$prefix.'_'.bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        self::$scratch[$dir] = getmypid();

        return $dir;
    }

    /** Recursive delete, limited to mox3* directories directly under the temp root. */
    public static function deleteTree(string $dir): void
    {
        if (dirname($dir) !== self::tempRoot() || ! str_starts_with(basename($dir), 'mox3')) {
            throw new RuntimeException("Refusing to delete [{$dir}].");
        }
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
        unset(self::$scratch[$dir]);
    }

    private function initdb(): void
    {
        $pwFile = $this->dir.'/pwfile';
        touch($pwFile);
        chmod($pwFile, 0600);
        file_put_contents($pwFile, $this->password."\n");

        $this->process([
            $this->binDir.'/initdb', '-D', $this->dataDir(), '-U', $this->superuser, '--pwfile='.$pwFile,
            '--auth=scram-sha-256', '--encoding=UTF8', '--locale=C', '--no-sync',
        ]);
        unlink($pwFile);

        file_put_contents($this->dataDir().'/postgresql.conf', implode("\n", [
            '',
            "listen_addresses = '127.0.0.1'",
            "unix_socket_directories = ''",
            "password_encryption = 'scram-sha-256'",
            'max_connections = 30',
            'shared_buffers = 16MB',
            'max_prepared_transactions = 5',
            'wal_level = logical',
            'fsync = off',
            'synchronous_commit = off',
            'full_page_writes = off',
            '',
        ]), FILE_APPEND);
    }

    private function boot(): void
    {
        // The free port can be taken between the check and the start, so retry.
        for ($attempt = 1; ; $attempt++) {
            $this->port = self::freePort();
            try {
                $this->process([
                    $this->binDir.'/pg_ctl', 'start', '-D', $this->dataDir(), '-l', $this->dir.'/server.log',
                    '-w', '-t', '60', '-o', '-p '.$this->port,
                ]);
                break;
            } catch (Throwable $e) {
                if ($attempt === 3) {
                    throw new RuntimeException($e->getMessage()."\n".@file_get_contents($this->dir.'/server.log'), 0, $e);
                }
            }
        }

        $this->running = true;
        $this->assertOurs();
    }

    /** @return list<string> */
    private function lines(string $sql): array
    {
        $out = $this->sql($sql);

        return $out === '' ? [] : explode("\n", $out);
    }

    /**
     * @param  list<string>  $argv
     * @param  array<string, string>  $env
     */
    private function process(array $argv, array $env = [], ?string $stdin = null): string
    {
        $strip = array_fill_keys(self::inheritedPgEnv(), false);
        $process = new Process($argv, $this->dir, $env + ['LC_ALL' => 'C'] + $strip, $stdin, 120);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException(basename($argv[0])." on [{$this->name}] failed: ".trim($process->getErrorOutput()));
        }

        return $process->getOutput();
    }

    private static function registerCleanup(): void
    {
        if (self::$cleanupRegistered) {
            return;
        }
        self::$cleanupRegistered = true;

        register_shutdown_function(self::stopAll(...));

        if (! function_exists('pcntl_async_signals')) {
            return;
        }
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, static function (int $signal): void {
                self::stopAll();
                pcntl_signal($signal, SIG_DFL);
                posix_kill(getmypid(), $signal);
            });
        }
    }
}
