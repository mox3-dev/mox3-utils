<?php

namespace Mox3\Utils\DbSync;

final class ShellCommands
{
    public const CHARSET = 'utf8mb4';

    /** A database holding this table may be erased by --push-remote. Never dumped. */
    public const MARKER = 'mox3_sync_target';

    public static function sameEndpoint(string $hostA, int $portA, string $hostB, int $portB): bool
    {
        return $hostA === $hostB && $portA === $portB;
    }

    /**
     * The endpoint as command-line options, for commands that erase. The client
     * reads ~/.my.cnf after our option file, so a host there would win over the
     * checked one; the command line wins over both. No port for localhost: that
     * is a socket, and some clients switch to TCP when given a port.
     *
     * @return list<string>
     */
    public static function endpointArgs(string $host, int $port): array
    {
        if ($host === '' || strtolower($host) === 'localhost') {
            return ['--host=localhost'];
        }

        return ["--host={$host}", "--port={$port}"];
    }

    public static function tunnelArgs(string $sshTarget, string $tunnelRemote, int $localPort): array
    {
        [$remoteHost, $remotePort] = array_pad(explode(':', $tunnelRemote, 2), 2, '3306');

        return [
            'ssh', '-o', 'StrictHostKeyChecking=no', '-o', 'ExitOnForwardFailure=yes',
            '-L', "{$localPort}:{$remoteHost}:{$remotePort}",
            '-N', $sshTarget,
        ];
    }

    public static function resetDatabaseSql(string $database, string $charset = self::CHARSET): string
    {
        $name = str_replace('`', '``', $database);

        return sprintf(
            'SET FOREIGN_KEY_CHECKS=0; DROP DATABASE IF EXISTS `%1$s`; '
            .'CREATE DATABASE `%1$s` CHARACTER SET %2$s COLLATE %2$s_unicode_ci; SET FOREIGN_KEY_CHECKS=1;',
            $name,
            $charset
        );
    }

    /**
     * The reset for a push. The proof is checked again on the connection that
     * drops, in case the host now resolves to another server: either statement
     * is an error, which stops the client, if the database is not as expected.
     * The marker comes back at once, so a failed import can be rerun.
     */
    public static function pushResetSql(string $database, bool $empty): string
    {
        $proof = $empty
            ? 'SELECT 1 FROM DUAL WHERE IF('.self::contentsSql($database).' > 0, (SELECT 1 UNION ALL SELECT 2), 0)'
            : self::markerProofSql($database);

        return $proof.'; '.self::resetDatabaseSql($database).' '.self::createMarkerSql($database);
    }

    public static function createMarkerSql(string $database): string
    {
        return 'CREATE TABLE '.self::markerTable($database).' (id TINYINT PRIMARY KEY);';
    }

    /** An error unless the marker exists, resolving the name exactly as DROP DATABASE does. */
    public static function markerProofSql(string $database): string
    {
        return 'SELECT 1 FROM '.self::markerTable($database).' LIMIT 0';
    }

    /**
     * Expression counting everything in a database. Case is ignored because some
     * servers ignore it; hex, so the name needs no escaping under any sql_mode.
     */
    public static function contentsSql(string $database): string
    {
        $name = 'LOWER(_utf8mb4 0x'.bin2hex($database).')';

        return "((SELECT COUNT(*) FROM information_schema.tables WHERE LOWER(table_schema) = {$name})"
            ." + (SELECT COUNT(*) FROM information_schema.routines WHERE LOWER(routine_schema) = {$name})"
            ." + (SELECT COUNT(*) FROM information_schema.events WHERE LOWER(event_schema) = {$name}))";
    }

    public static function holdsMarkerSql(string $database): string
    {
        return "SELECT CONCAT('moxmarker=', COUNT(*)) FROM information_schema.tables WHERE LOWER(table_schema) = LOWER(_utf8mb4 0x"
            .bin2hex($database).") AND LOWER(table_name) = '".self::MARKER."'";
    }

    private static function markerTable(string $database): string
    {
        return '`'.str_replace('`', '``', $database).'`.`'.self::MARKER.'`';
    }

    /**
     * $readOnlySource is for a source login that has only SELECT and SHOW VIEW:
     * events, routines and triggers are left out (EVENT and TRIGGER, which they
     * need, also allow changes). mysqldump dumps triggers by default, so
     * --skip-triggers is passed explicitly. Off, the options are unchanged.
     */
    public static function dumpOptions(bool $dataOnly, bool $readOnlySource = false): string
    {
        $opts = [
            '--single-transaction', '--quick', '--no-tablespaces',
            '--set-gtid-purged=OFF', '--default-character-set='.self::CHARSET,
        ];

        if ($dataOnly) {
            $opts[] = '--no-create-info';
        } elseif (! $readOnlySource) {
            $opts[] = '--routines';
            $opts[] = '--triggers';
            $opts[] = '--events';
        }

        if ($readOnlySource) {
            $opts[] = '--skip-triggers';
        }

        return implode(' ', $opts);
    }

    /**
     * Build the WHERE clause that keeps only the last N days of a log table.
     * Integer/decimal columns hold Unix epoch seconds, so the cutoff is wrapped
     * in UNIX_TIMESTAMP(); datetime/timestamp columns compare against DATE_SUB
     * directly. The column is always backtick-quoted (and any backtick in the
     * name is doubled).
     */
    public static function retentionCutoffSql(string $column, string $dataType, int $days): string
    {
        $isEpoch = in_array(
            strtolower($dataType),
            ['int', 'bigint', 'smallint', 'mediumint', 'tinyint', 'decimal', 'float', 'double'],
            true
        );

        $cutoff = $isEpoch
            ? "UNIX_TIMESTAMP(DATE_SUB(CURDATE(), INTERVAL {$days} DAY))"
            : "DATE_SUB(CURDATE(), INTERVAL {$days} DAY)";

        $quoted = str_replace('`', '``', $column);

        return "`{$quoted}` >= {$cutoff}";
    }

    /**
     * Options for an append pass (one trimmed table). Same base flags as the main
     * pass, but never the DB-level flags --routines/--events (already dumped once
     * in pass 1). Triggers on the trimmed table are dumped here by mysqldump's
     * default (unless $readOnlySource, which skips them on every pass); the table was --ignore-table'd in pass 1 so nothing duplicates.
     * --no-create-info only when dumping data only, matching the main pass.
     */
    public static function appendDumpOptions(bool $dataOnly, bool $readOnlySource = false): string
    {
        $opts = [
            '--single-transaction', '--quick', '--no-tablespaces',
            '--set-gtid-purged=OFF', '--default-character-set='.self::CHARSET,
        ];

        if ($dataOnly) {
            $opts[] = '--no-create-info';
        }

        if ($readOnlySource) {
            $opts[] = '--skip-triggers';
        }

        return implode(' ', $opts);
    }

    /**
     * Main-pass dump over a direct/tunnelled connection. When $ignoreTables is
     * non-empty each table is excluded via --ignore-table=<db>.<table> (structure
     * and data both), so a later append pass can re-add it with a WHERE filter.
     * An empty list produces a byte-identical command to the plain full dump.
     *
     * @param list<string> $ignoreTables
     */
    public static function directDumpCommand(string $mysqldumpBin, string $cnf, string $options, string $database, string $dumpFile, array $ignoreTables = []): string
    {
        $ignore = '';
        foreach ($ignoreTables as $table) {
            $ignore .= ' --ignore-table='.escapeshellarg("{$database}.{$table}");
        }

        return sprintf(
            '%s --defaults-extra-file=%s %s%s %s | gzip > %s',
            escapeshellarg($mysqldumpBin),
            escapeshellarg($cnf),
            $options,
            $ignore,
            escapeshellarg($database),
            escapeshellarg($dumpFile)
        );
    }

    /**
     * Append pass over a direct/tunnelled connection: dump a single table through
     * a --where filter and APPEND it to the existing gzip. Concatenated gzip
     * members decompress as one stream, and this mysqldump emits its own
     * CREATE TABLE + filtered INSERTs, so the combined file is a valid dump.
     */
    public static function appendDumpCommand(string $mysqldumpBin, string $cnf, string $options, string $database, string $table, string $where, string $dumpFile): string
    {
        return sprintf(
            '%s --defaults-extra-file=%s %s --where=%s %s %s | gzip >> %s',
            escapeshellarg($mysqldumpBin),
            escapeshellarg($cnf),
            $options,
            escapeshellarg($where),
            escapeshellarg($database),
            escapeshellarg($table),
            escapeshellarg($dumpFile)
        );
    }

    /**
     * Dump a remote DB by running mysqldump over SSH. The remote script, which
     * carries the credentials (base64) for a temp 0600 option file, is the
     * command's stdin: nothing secret is in any argv, local or remote. The
     * database name travels as base64 too and is only used as a quoted variable.
     * ssh's stdout is piped to gzip into the local dump file.
     *
     * The remote bash reads the script from the same stdin, so the client gets
     * </dev/null: otherwise it could swallow the lines after it.
     */
    public static function sshDumpCommand(
        string $sshTarget,
        string $database,
        string $options,
        string $username,
        string $password,
        string $dumpFile,
        array $ignoreTables = []
    ): StdinCommand {
        $lines = self::remoteCnfSetupLines($username, $password);
        $lines[] = self::remoteDecodeVar('DB', $database);

        if ($ignoreTables !== []) {
            $lines[] = self::remoteDecodeVar('IGN_RAW', implode("\n", $ignoreTables));
            $lines[] = 'IGNARGS=()';
            $lines[] = 'while IFS= read -r t; do [ -n "$t" ] && IGNARGS+=(--ignore-table="$DB.$t"); done <<< "$IGN_RAW"';
            $lines[] = 'mysqldump --defaults-extra-file="$CNF" '.$options.' "${IGNARGS[@]}" -- "$DB" </dev/null';
        } else {
            $lines[] = 'mysqldump --defaults-extra-file="$CNF" '.$options.' -- "$DB" </dev/null';
        }

        $lines[] = 'rc=$?';
        $lines[] = 'rm -f "$CNF"';
        $lines[] = 'exit $rc';

        return new StdinCommand(
            sprintf('%s | gzip > %s', self::sshBash($sshTarget), escapeshellarg($dumpFile)),
            implode("\n", $lines)."\n"
        );
    }

    /**
     * Append pass over SSH: dump one table through a --where filter and APPEND it
     * to the existing gzip. The WHERE clause and table name ship as base64 shell
     * variables (like the DB name) so untrusted bytes never sit literally in the
     * script, and credentials stay in the remote option file.
     */
    public static function sshAppendCommand(
        string $sshTarget,
        string $database,
        string $table,
        string $options,
        string $username,
        string $password,
        string $where,
        string $dumpFile
    ): StdinCommand {
        $lines = self::remoteCnfSetupLines($username, $password);
        $lines[] = self::remoteDecodeVar('DB', $database);
        $lines[] = self::remoteDecodeVar('TBL', $table);
        $lines[] = self::remoteDecodeVar('WHERE', $where);
        $lines[] = 'mysqldump --defaults-extra-file="$CNF" '.$options.' --where="$WHERE" -- "$DB" "$TBL" </dev/null';
        $lines[] = 'rc=$?';
        $lines[] = 'rm -f "$CNF"';
        $lines[] = 'exit $rc';

        return new StdinCommand(
            sprintf('%s | gzip >> %s', self::sshBash($sshTarget), escapeshellarg($dumpFile)),
            implode("\n", $lines)."\n"
        );
    }

    /**
     * Run a read-only query on the remote source over SSH for introspection
     * (information_schema lookups). Batch mode (-N) prints tab-separated,
     * newline-delimited rows to stdout. The SQL travels as base64 (decoded into
     * "$SQL") and credentials live in the remote option file, so neither the
     * query text nor the password ever reaches argv.
     */
    public static function sshQueryCommand(
        string $sshTarget,
        string $username,
        string $password,
        string $sql
    ): StdinCommand {
        $lines = self::remoteCnfSetupLines($username, $password);
        $lines[] = self::remoteDecodeVar('SQL', $sql);
        $lines[] = 'mysql --defaults-extra-file="$CNF" -N -e "$SQL" </dev/null';
        $lines[] = 'rc=$?';
        $lines[] = 'rm -f "$CNF"';
        $lines[] = 'exit $rc';

        return new StdinCommand(self::sshBash($sshTarget), implode("\n", $lines)."\n");
    }

    private static function sshBash(string $sshTarget): string
    {
        return 'ssh -o StrictHostKeyChecking=no '.escapeshellarg($sshTarget).' bash -s';
    }

    /**
     * The remote preamble that materializes a 0600 [client] option file from a
     * base64 blob in the script — so the password never reaches argv.
     *
     * @return list<string>
     */
    private static function remoteCnfSetupLines(string $username, string $password): array
    {
        $clientConfig = "[client]\n"
            .'user="'.self::escapeOptionValue($username)."\"\n"
            .'password="'.self::escapeOptionValue($password)."\"\n";

        return [
            'CNF="$(mktemp)" || exit 1',
            'chmod 600 "$CNF"',
            "printf '%s' ".self::singleQuote(base64_encode($clientConfig)).' | base64 -d > "$CNF"',
        ];
    }

    /** Build a remote `NAME="$(... base64 -d)"` line so $plain never appears literally. */
    private static function remoteDecodeVar(string $name, string $plain): string
    {
        return "{$name}=\"\$(printf '%s' ".self::singleQuote(base64_encode($plain))." | base64 -d)\"";
    }

    private static function escapeOptionValue(string $value): string
    {
        return str_replace(
            ['\\', '"', "\n", "\r", "\t"],
            ['\\\\', '\\"', '\\n', '\\r', '\\t'],
            $value
        );
    }

    private static function singleQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    /**
     * Strip DEFINER=`user`@`host` clauses from triggers/views/routines/events.
     * Runs always — the source server's account (e.g. root3@%) does not exist on
     * the target and would abort the import with Error 1449. LC_ALL=C so awk
     * treats the stream as raw bytes (binary blob bytes crash a UTF-8 locale awk).
     */
    public static function definerStripFilter(): string
    {
        return 'LC_ALL=C awk \'{ gsub(/DEFINER=`[^`]+`@`[^`]+`/, ""); print }\'';
    }

    /**
     * Physically remove `CONSTRAINT ... FOREIGN KEY` DDL lines (and fix the
     * dangling comma on the preceding line). Legacy FKs referencing non-unique
     * columns are rejected at CREATE time by MySQL 8.0.19+/8.4/9.x — a structural
     * rejection SET FOREIGN_KEY_CHECKS=0 cannot bypass. Anchored to DDL
     * indentation so data lines are untouched. LC_ALL=C for raw-byte safety.
     */
    public static function foreignKeyStripFilter(): string
    {
        return 'LC_ALL=C awk \'{ if ($0 ~ /^[[:space:]]*CONSTRAINT `[^`]+` FOREIGN KEY/) next; if (h) { if ($0 ~ /^\)/ && p ~ /,[[:space:]]*$/) sub(/,[[:space:]]*$/, "", p); print p } p=$0; h=1 } END { if (h) print p }\'';
    }

    public static function importCommand(string $mysqlBin, string $cnf, string $database, string $dumpFile, bool $stripForeignKeys = false, string $endpointOptions = ''): string
    {
        $preamble = "SET SESSION innodb_strict_mode=0; SET FOREIGN_KEY_CHECKS=0; SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';";
        $postamble = 'SET FOREIGN_KEY_CHECKS=1;';

        $filters = self::definerStripFilter();
        if ($stripForeignKeys) {
            $filters .= ' | '.self::foreignKeyStripFilter();
        }

        return sprintf(
            '( echo %s; gunzip < %s; echo %s ) | %s | %s --defaults-extra-file=%s%s --max_allowed_packet=512M --net_buffer_length=16384 %s',
            escapeshellarg($preamble),
            escapeshellarg($dumpFile),
            escapeshellarg($postamble),
            $filters,
            escapeshellarg($mysqlBin),
            escapeshellarg($cnf),
            $endpointOptions === '' ? '' : ' '.$endpointOptions,
            escapeshellarg($database)
        );
    }
}
