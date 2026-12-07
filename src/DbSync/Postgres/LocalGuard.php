<?php

namespace Mox3\Utils\DbSync\Postgres;

use Mox3\Utils\DbSync\AccessSettings;

/**
 * Decides whether a Postgres database may be replaced. Judges the TARGET only;
 * the source is never an input (a source reached over ssh at 127.0.0.1:5432 is
 * remote even when the target has the same host, port and name). The server
 * system identifiers decide whether both ends are the same cluster.
 */
final class LocalGuard
{
    /**
     * The command never runs in production, dump-only included.
     *
     * @return list<string>
     */
    public static function productionProblems(string ...$environments): array
    {
        foreach ($environments as $env) {
            if (in_array(strtolower(trim($env)), ['production', 'prod'], true)) {
                return ['db:sync-production does not run in a production environment.'];
            }
        }

        return [];
    }

    /**
     * Problems visible from configuration alone (no connection needed).
     *
     * @param  list<string>  $localHosts
     * @return list<string>
     */
    public static function configProblems(string $appEnv, AccessSettings $target, array $localHosts, string $maintenanceDatabase): array
    {
        $problems = [];
        $env = strtolower(trim($appEnv));

        if ($env === 'production' || $env === 'prod') {
            $problems[] = "APP_ENV is [{$appEnv}]; the sync never replaces a database in a production environment.";
        }

        if ($target->access !== 'direct') {
            $problems[] = "The target connection uses access [{$target->access}]; the target must be reached directly, never through ssh or a tunnel.";
        }

        if (! self::isLocalHost($target->host, $localHosts)) {
            $problems[] = "The target host [{$target->host}] is not local. Use a loopback address or a socket, or list the host in mox3-utils.local_hosts if it really is this machine.";
        }

        $db = $target->database;
        $forbidden = array_merge(['', 'postgres', 'template0', 'template1'], [strtolower(trim($maintenanceDatabase))]);
        if (in_array(strtolower($db), $forbidden, true)) {
            $problems[] = "The target database [{$db}] is a system or maintenance database and cannot be replaced.";
        }
        if (stripos($db, 'mox3sync_') === 0) {
            $problems[] = "The target database name [{$db}] uses the reserved prefix mox3sync_.";
        }

        return $problems;
    }

    /**
     * Problems visible once connected to the target and the source.
     *
     * @param  list<string>  $localHosts
     * @param  ?string  $serverAddr  inet_server_addr() on the target; null = unix socket
     * @return list<string>
     */
    public static function serverProblems(array $localHosts, ?string $serverAddr, ?string $sourceSystemId, ?string $localSystemId): array
    {
        $problems = [];

        if ($serverAddr !== null) {
            $addr = preg_replace('#/(32|128)$#', '', trim($serverAddr));
            if (! self::isLocalHost((string) $addr, $localHosts)) {
                $problems[] = "The target server answers on address [{$serverAddr}], which is not local (a forwarded port to another machine?). List it in mox3-utils.local_hosts only if it really is this machine.";
            }
        }

        $unreadable = 'the server does not let this login read pg_control_system(); --dump-only still works.';
        $src = $sourceSystemId === null ? '' : trim($sourceSystemId);
        $loc = $localSystemId === null ? '' : trim($localSystemId);

        if ($src === '') {
            $problems[] = "Cannot identify the source cluster: {$unreadable}";
        }
        if ($loc === '') {
            $problems[] = "Cannot identify the local cluster: {$unreadable}";
        }
        if ($src !== '' && $loc !== '' && $src === $loc) {
            $problems[] = 'The source and the target are the same cluster (same system identifier); the sync would replace the database it reads from.';
        }

        return $problems;
    }

    /** @param  list<string>  $localHosts */
    private static function isLocalHost(string $host, array $localHosts): bool
    {
        $h = strtolower(trim($host));

        // libpq reads a comma as a list of hosts to try in turn.
        if (str_contains($h, ',')) {
            return false;
        }

        if ($h === '' || $h[0] === '/' || $h === 'localhost') {
            return true;
        }
        if (self::isLoopbackIp($h)) {
            return true;
        }

        foreach ($localHosts as $entry) {
            $e = strtolower(trim((string) $entry));
            if ($e !== '' && $e === $h) {
                return true;
            }
        }

        return false;
    }

    private static function isLoopbackIp(string $h): bool
    {
        if (strlen($h) > 2 && $h[0] === '[' && substr($h, -1) === ']') {
            $h = substr($h, 1, -1);
        }
        if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return explode('.', $h)[0] === '127';
        }
        if (filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return false;
        }
        $bin = inet_pton($h);
        if ($bin === false) {
            return false;
        }
        if ($bin === str_repeat("\0", 15)."\x01") {
            return true;
        }

        // ::ffff:127.x.x.x
        return substr($bin, 0, 12) === str_repeat("\0", 10)."\xff\xff" && $bin[12] === "\x7f";
    }
}
