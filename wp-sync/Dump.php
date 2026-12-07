<?php

namespace Mox3\WpSync;

use RuntimeException;

/** Decides whether a dump file is whole. */
final class Dump
{
    /** MariaDB's first line, which a MySQL client rejects. */
    private const SANDBOX = '#\A/\*M?!999999\\\\- enable the sandbox mode \*/\s*\z#';

    private const GTID = 'SET @@GLOBAL.GTID_PURGED=';

    /**
     * Catches accidents, such as a dump of several databases. It is no defense against
     * a hostile server, whose dump runs with the local database login.
     *
     * @param  list<string>  $tables  tables it must create
     * @param  bool  $foreign  from another server: also refuse statements that act outside this database
     * @param  bool  $rows  whether it may hold rows
     */
    public static function check(string $file, string $name, array $tables, bool $foreign, bool $rows = true): void
    {
        $handle = fopen($file, 'r');
        $first = $last = null;
        $missing = array_flip($tables);

        while (($line = fgets($handle)) !== false) {
            if ($first === null && preg_match(self::SANDBOX, $line)) {
                continue;
            }
            $first ??= $line;
            if (trim($line) !== '') {
                $last = $line;
            }
            if (preg_match('/\ACREATE TABLE (?:IF NOT EXISTS )?`([^`]+)`/', $line, $match)) {
                unset($missing[$match[1]]);
            }
            if (! $rows && preg_match('/\A(INSERT|REPLACE)\s/', $line)) {
                fclose($handle);
                throw new RuntimeException("The {$name} holds rows.");
            }
            // Rows cannot trip this: mysqldump writes line breaks in data as \n.
            if ($foreign && ! str_starts_with($line, self::GTID) && preg_match('#\A\s*(?:/\*!\d+\s*)?(?:USE\s|(?:CREATE|DROP|ALTER)\s+(?:DATABASE|SCHEMA)\b|SET\s+(?:@@)?GLOBAL\b|SET\s+PERSIST|GRANT\s|\\\\|source\s|system\s)#i', $line, $match)) {
                fclose($handle);
                throw new RuntimeException("The {$name} contains a statement that reaches outside its own database: ".trim($match[0]));
            }
        }
        fclose($handle);

        if (! preg_match('/\A-- (?:MySQL|MariaDB) dump /', (string) $first)) {
            throw new RuntimeException("The {$name} does not start like a database dump.");
        }
        if (! str_starts_with((string) $last, '-- Dump completed')) {
            throw new RuntimeException("The {$name} is cut off: its closing line is missing.");
        }
        if ($missing) {
            throw new RuntimeException("The {$name} is missing: ".implode(', ', array_keys($missing)).'.');
        }
    }

    /**
     * Copies a dump, leaving out what the local server would reject: MariaDB's
     * first line, and the GTID history of the server it came from.
     *
     * @param  resource  $out
     */
    public static function append($out, string $file): void
    {
        $handle = fopen($file, 'r');
        $first = true;
        $skipping = false;
        while (($line = fgets($handle)) !== false) {
            if ($skipping || str_starts_with($line, self::GTID)) {
                $skipping = ! str_ends_with(rtrim($line), ';');
            } elseif (! $first || ! preg_match(self::SANDBOX, $line)) {
                self::write($out, $line);
            }
            $first = false;
        }
        fclose($handle);
        self::write($out, "\n");
    }

    /** @param resource $out */
    private static function write($out, string $data): void
    {
        if (fwrite($out, $data) !== strlen($data)) {
            throw new RuntimeException('Could not write the dump file.');
        }
    }
}
