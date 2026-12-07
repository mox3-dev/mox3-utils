<?php

namespace Mox3\Utils\DbSync\Postgres;

/** Finds the Postgres clients on this machine. */
final class PgBinaries
{
    private const NAMES = ['psql', 'pg_dump', 'pg_restore'];

    private const INSTALL_DIRS = [
        '/opt/homebrew/opt/postgresql@*/bin',
        '/usr/local/opt/postgresql@*/bin',
        '/usr/lib/postgresql/*/bin',
        '/opt/homebrew/opt/libpq/bin',
    ];

    private readonly ?string $binDir;

    /** @var list<string> */
    private readonly array $installDirs;

    /** @var array<string, ?int> */
    private array $majors = [];

    /** @var ?list<PgBinarySet> */
    private ?array $sets = null;

    /**
     * @param  ?string  $binDir  when set, the only place searched
     * @param  ?list<string>  $installDirs  glob patterns searched after PATH
     */
    public function __construct(?string $binDir, private readonly PgRunner $runner, ?array $installDirs = null)
    {
        $binDir = trim((string) $binDir);
        $this->binDir = $binDir === '' ? null : ($binDir === '/' ? '/' : rtrim($binDir, '/'));
        $this->installDirs = $installDirs ?? self::INSTALL_DIRS;
    }

    /** The first client of this name, whatever its version. */
    public function any(string $name): string
    {
        foreach ($this->dirs() as $dir) {
            if ($this->usable("{$dir}/{$name}")) {
                return "{$dir}/{$name}";
            }
        }

        throw new \RuntimeException($this->binDir !== null
            ? "No working {$name} in mox3-utils.postgres.bin_dir [{$this->binDir}]."
            : "No working {$name} found on PATH or in the usual Postgres directories. Install the Postgres clients or set mox3-utils.postgres.bin_dir.");
    }

    /** A full set of clients with exactly this major version. */
    public function forMajor(int $major): ?PgBinarySet
    {
        foreach ($this->sets() as $set) {
            if ($set->major === $major) {
                return $set;
            }
        }

        return null;
    }

    /** The full set with the lowest major version that is at least this one. */
    public function atLeast(int $major): ?PgBinarySet
    {
        $best = null;
        foreach ($this->sets() as $set) {
            if ($set->major >= $major && ($best === null || $set->major < $best->major)) {
                $best = $set;
            }
        }

        return $best;
    }

    /**
     * Every directory with all three clients at one major version, in search order.
     *
     * @return list<PgBinarySet>
     */
    public function sets(): array
    {
        if ($this->sets !== null) {
            return $this->sets;
        }

        $sets = [];
        foreach ($this->dirs() as $dir) {
            $majors = [];
            foreach (self::NAMES as $name) {
                $majors[] = $this->usable("{$dir}/{$name}") ? $this->major("{$dir}/{$name}") : null;
            }
            if ($majors[0] !== null && count(array_unique($majors)) === 1) {
                $sets[] = new PgBinarySet($dir, $majors[0]);
            }
        }

        return $this->sets = $sets;
    }

    /** Major version out of `--version` output: "pg_dump (PostgreSQL) 18.7 (Homebrew)". */
    public static function parseMajor(string $output): ?int
    {
        return preg_match('/\(PostgreSQL\)\s+(\d+)/', $output, $match) === 1 ? (int) $match[1] : null;
    }

    private function major(string $bin): ?int
    {
        if (! array_key_exists($bin, $this->majors)) {
            $result = $this->runner->run([$bin, '--version'], throw: false);
            $this->majors[$bin] = $result->ok() ? self::parseMajor($result->stdout) : null;
        }

        return $this->majors[$bin];
    }

    private function usable(string $bin): bool
    {
        if (! is_file($bin) || ! is_executable($bin)) {
            return false;
        }

        // Debian's wrapper picks a version per server, so --version says little about a later call.
        // The real clients are in /usr/lib/postgresql.
        if ($this->binDir === null && basename((string) realpath($bin)) === 'pg_wrapper') {
            return false;
        }

        return $this->major($bin) !== null;
    }

    /** @return list<string> */
    private function dirs(): array
    {
        if ($this->binDir !== null) {
            return [$this->binDir];
        }

        $dirs = explode(PATH_SEPARATOR, (string) getenv('PATH'));
        foreach ($this->installDirs as $pattern) {
            $found = glob($pattern) ?: [];
            rsort($found, SORT_NATURAL);
            array_push($dirs, ...$found);
        }

        // Absolute only: a relative PATH entry would depend on the current directory.
        $dirs = array_filter($dirs, static fn (string $dir): bool => str_starts_with($dir, '/'));

        return array_values(array_unique(array_map(static fn (string $dir): string => rtrim($dir, '/'), $dirs)));
    }
}
