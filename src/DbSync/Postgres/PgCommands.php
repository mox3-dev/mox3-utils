<?php

namespace Mox3\Utils\DbSync\Postgres;

/** Arguments, environment and remote scripts for the Postgres clients. Pure: runs nothing. */
final class PgCommands
{
    private const SEARCH_PATH = "SET search_path = pg_catalog;\n";

    /** @return array<string, string> */
    public static function env(PgEndpoint $endpoint, string $passfile, bool $readOnly): array
    {
        return self::settings($endpoint, $readOnly) + [
            'PGPASSFILE' => $passfile,
        ] + array_filter([
            'PGSSLCERT' => $endpoint->sslcert,
            'PGSSLKEY' => $endpoint->sslkey,
            'PGSSLROOTCERT' => $endpoint->sslrootcert,
        ], static fn (?string $value): bool => $value !== null && $value !== '');
    }

    /** SQL for psqlArgs(), read from stdin. Adding the search_path twice is a no-op. */
    public static function sql(string $sql): string
    {
        return str_starts_with($sql, self::SEARCH_PATH) ? $sql : self::SEARCH_PATH.$sql;
    }

    /** @return list<string> */
    public static function psqlArgs(string $bin): array
    {
        return [$bin, '-X', '-w', '-q', '-A', '-t', '-v', 'ON_ERROR_STOP=1'];
    }

    /** @return list<string> */
    public static function dumpArgs(string $bin, bool $dataOnly, ?string $file = null): array
    {
        return [
            $bin, '-w', '-Fc', '--no-subscriptions', '--lock-wait-timeout=30000',
            ...($dataOnly ? ['--data-only'] : []),
            ...($file !== null ? ['-f', $file] : []),
        ];
    }

    /** @return list<string> */
    public static function restoreArgs(string $bin, string $file, string $database): array
    {
        // libpq reads such a -d value as a connection string, which could name another server.
        if ($database === '' || str_contains($database, '=') || str_contains($database, '://')) {
            throw new \InvalidArgumentException("Refusing to restore into database name \"{$database}\".");
        }

        return [$bin, '-w', '--exit-on-error', '--no-tablespaces', '-d', $database, $file];
    }

    /** @return list<string> */
    public static function verifyArgs(string $bin, string $file): array
    {
        return [$bin, '-f', '/dev/null', $file];
    }

    /** Runs the script it gets on stdin. @return list<string> */
    public static function sshArgs(string $target): array
    {
        return ['ssh', '-o', 'StrictHostKeyChecking=accept-new', '--', $target, 'bash', '-s'];
    }

    /**
     * Bash script for the ssh host. It holds the password (base64), so it may only travel on stdin.
     * Works with bash 3.2. Everything is in a function called on the last line, so a script cut off
     * in transit runs nothing. The client runs in the background because bash delays traps while it
     * waits for a foreground command.
     *
     * @param  list<string>  $command  for example psqlArgs('psql') or dumpArgs('pg_dump', false)
     * @param  ?string  $sql  fed to the client on stdin; null gives it /dev/null
     */
    public static function remoteScript(PgEndpoint $endpoint, bool $readOnly, array $command, ?string $sql = null): string
    {
        $passfile = self::decode(PgPassFile::render($endpoint->password));

        $exports = '';
        foreach (self::settings($endpoint, $readOnly) as $name => $value) {
            $exports .= "  value=\$(".self::decode($value).") || exit 1\n  export {$name}=\"\$value\"\n";
        }

        $args = '';
        foreach (array_values($command) as $i => $arg) {
            $args .= "  command[{$i}]=\$(".self::decode($arg).") || exit 1\n";
        }

        $run = $sql === null
            ? '"${command[@]}" </dev/null &'
            : self::decode(self::sql($sql)).' | "${command[@]}" &';

        return <<<BASH
        mox3_sync() {
          set +xv
          umask 077
          local name value command status
          command=()
          mox3_dir=
          mox3_pid=
          compgen -e >/dev/null || exit 1
          for name in \$(compgen -e); do
            case "\$name" in PG*) unset "\$name" || exit 1 ;; esac
          done
          trap 'mox3_status=\$?
            trap "" HUP INT TERM PIPE
            if [ -n "\$mox3_pid" ]; then kill "\$mox3_pid" 2>/dev/null; wait "\$mox3_pid" 2>/dev/null; fi
            if [ -n "\$mox3_dir" ]; then rm -rf -- "\$mox3_dir"; fi
            exit "\$mox3_status"' EXIT
          trap 'exit 129' HUP
          trap 'exit 130' INT
          trap 'exit 141' PIPE
          trap 'exit 143' TERM
          mox3_dir=\$(mktemp -d "\${TMPDIR:-/tmp}/mox3sync.XXXXXX") || exit 1
          {$passfile} >"\$mox3_dir/pgpass" || exit 1
        {$exports}  export PGPASSFILE="\$mox3_dir/pgpass"
        {$args}  {$run}
          mox3_pid=\$!
          wait "\$mox3_pid"
          status=\$?
          mox3_pid=
          exit "\$status"
        }
        mox3_sync

        BASH;
    }

    /** Prints the ssh host's pg_dump and psql versions, one per line. No credentials. */
    public static function remoteVersionScript(): string
    {
        return <<<'BASH'
        mox3_versions() {
          pg_dump --version </dev/null || exit
          psql --version </dev/null || exit
          exit 0
        }
        mox3_versions

        BASH;
    }

    /** Settings that mean the same on any machine. @return array<string, string> */
    private static function settings(PgEndpoint $endpoint, bool $readOnly): array
    {
        return array_filter([
            'PGHOST' => $endpoint->host,
            'PGPORT' => (string) $endpoint->port,
            'PGUSER' => $endpoint->username,
            'PGDATABASE' => $endpoint->database,
            'PGSSLMODE' => (string) $endpoint->sslmode,
        ], static fn (string $value): bool => $value !== '') + [
            'PGCONNECT_TIMEOUT' => '10',
            'PGAPPNAME' => 'mox3-utils',
            'PGCLIENTENCODING' => 'UTF8',
        ] + ($readOnly ? ['PGOPTIONS' => '-c default_transaction_read_only=on'] : []);
    }

    /** printf is a bash builtin, so the value is on no command line. */
    private static function decode(#[\SensitiveParameter] string $value): string
    {
        return "printf %s '".base64_encode($value)."' | base64 -d";
    }
}
