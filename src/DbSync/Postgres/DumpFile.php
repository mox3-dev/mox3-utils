<?php

namespace Mox3\Utils\DbSync\Postgres;

/** Custom-format dump files on this machine. They hold production data, so only their owner may read them. */
final class DumpFile
{
    /** Create an empty dump file and return its path. Never reuses an existing file. */
    public static function create(string $dir, string $database, string $suffix = ''): string
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Could not create the dump directory [{$dir}].");
        }

        $name = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $database.$suffix), '-');
        $base = rtrim($dir, '/').'/'.($name === '' ? 'database' : $name).'_'.date('Y-m-d_His');

        $path = "{$base}.dump";
        for ($n = 2; ! self::createExclusive($path); $n++) {
            // is_link: a dangling link also blocks the name, and file_exists() does not see it.
            if ($n > 1000 || (! file_exists($path) && ! is_link($path))) {
                throw new \RuntimeException("Could not create the dump file [{$path}].");
            }
            $path = "{$base}_{$n}.dump";
        }

        return $path;
    }

    /** Read the whole file back. `pg_restore --list` reads only the header, so it misses a truncated file. */
    public static function verify(PgRunner $runner, string $pgRestoreBin, string $file): void
    {
        clearstatcache(true, $file);
        if (! is_file($file) || filesize($file) === 0) {
            throw new \RuntimeException("The dump file [{$file}] is empty or missing.");
        }

        $result = $runner->run(PgCommands::verifyArgs($pgRestoreBin, $file), throw: false);
        if (! $result->ok()) {
            throw new \RuntimeException(rtrim("The dump file [{$file}] is damaged or incomplete. ".trim($result->stderr)));
        }
    }

    private static function createExclusive(string $path): bool
    {
        $umask = umask(0077);

        try {
            $handle = @fopen($path, 'x');
        } finally {
            umask($umask);
        }

        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
    }
}
