<?php

namespace Mox3\WpSync;

use RuntimeException;

/**
 * Everything that ever runs on the production server: three fixed, reading
 * commands. Nothing here uploads, imports or takes a command from a caller.
 */
final class Remote
{
    public function __construct(private Shell $shell, private string $ssh, private string $path)
    {
        // A leading dash would be read as an ssh option.
        if (! preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.@-]*\z/', $ssh)) {
            throw new RuntimeException("MOX3_SYNC 'ssh' is not a plain host name or alias.");
        }
        if (! preg_match('#\A[A-Za-z0-9_/][A-Za-z0-9_./-]*\z#', $path)) {
            throw new RuntimeException("MOX3_SYNC 'path' is not a plain path.");
        }
    }

    /**
     * `wp db query` loads wp-config.php only. Loading WordPress would run its init
     * hooks, and WP-Cron there writes to the database.
     *
     * @return array<string, list<string>>
     */
    public function probe(string $prefix): array
    {
        $file = tmpfile();
        fwrite($file, Sync::probeSql($prefix));

        $result = $this->wp(['db', 'query', '--skip-column-names'], stream_get_meta_data($file)['uri']);
        if ($result['code'] !== 0) {
            $reason = $result['err'] !== '' ? $result['err'] : self::reason($result['out']);
            throw new RuntimeException("Could not read production (is the table prefix {$prefix} there too?) (exit {$result['code']}): {$reason}");
        }

        return Sync::rows($result['out']);
    }

    /**
     * What a failed probe printed: WP Engine explains itself on stdout. Without our
     * own rows, anything a terminal would act on, or more than a glance. Not for a
     * dump, whose stdout is customer data.
     */
    private static function reason(string $output): string
    {
        $lines = preg_grep('/\Amox3\t/', explode("\n", $output), PREG_GREP_INVERT);

        return substr(trim((string) preg_replace('/[^\x20-\x7e]+/', ' ', implode(' ', $lines))), 0, 300);
    }

    /** @param list<string> $exclude */
    public function dump(string $file, array $exclude): void
    {
        $this->export($file, $exclude ? ['--exclude_tables='.implode(',', $exclude)] : []);
    }

    /**
     * No rows: wp-cli turns --no-data into an option mysqldump does not know.
     *
     * @param  list<string>  $tables
     */
    public function dumpStructure(string $file, array $tables): void
    {
        $this->export($file, ['--where=false', '--tables='.implode(',', $tables)]);
    }

    /** @param list<string> $options */
    private function export(string $file, array $options): void
    {
        $result = $this->wp(['db', 'export', '-', '--single-transaction', ...$options], null, $file);
        if ($result['code'] !== 0) {
            throw new RuntimeException("The production dump failed (exit {$result['code']}): {$result['err']}");
        }
    }

    /**
     * Runs in the site's folder: WP Engine's wp does not find the site by --path.
     *
     * @param  list<string>  $args
     * @return array{code: int, out: string, err: string}
     */
    private function wp(array $args, ?string $stdin = null, ?string $stdout = null): array
    {
        foreach ([$this->path, ...$args] as $token) {
            // The remote shell splits the line again; these characters survive it.
            if (! preg_match('#\A[A-Za-z0-9_./,=:@-]+\z#', $token)) {
                throw new RuntimeException("Refusing to send this to the server: {$token}");
            }
        }

        // The timeouts are long because WP Engine's gateway can take half a minute to answer.
        return $this->shell->run([
            'ssh', '-a', '-T',
            '-o', 'BatchMode=yes', '-o', 'ConnectTimeout=90', '-o', 'ServerAliveInterval=30', '-o', 'ServerAliveCountMax=10', '-o', 'ClearAllForwardings=yes',
            $this->ssh, 'cd', $this->path, '&&', 'wp', ...$args,
        ], $stdin, $stdout);
    }
}
