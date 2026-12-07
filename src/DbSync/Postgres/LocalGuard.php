<?php

namespace Mox3\Utils\DbSync\Postgres;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\SyncGuard;

/**
 * Decides whether a Postgres database may be replaced. Judges the TARGET only;
 * the source is never an input (a source reached over ssh at 127.0.0.1:5432 is
 * remote even when the target has the same host, port and name). The server
 * system identifiers decide whether both ends are the same cluster.
 */
final class LocalGuard
{
    /**
     * Problems visible from configuration alone (no connection needed).
     *
     * @param  list<string>  $localHosts
     * @return list<string>
     */
    public static function configProblems(AccessSettings $target, array $localHosts, string $maintenanceDatabase): array
    {
        $problems = [];
        $refusal = $target->isDirect()
            ? SyncGuard::localTargetRefusal($target, $localHosts)
            : "The target connection uses access [{$target->access}]; the target must be reached directly, never through ssh or a tunnel.";
        if ($refusal !== null) {
            $problems[] = $refusal;
        }

        $db = $target->database;
        $forbidden = array_merge(['', 'postgres', 'template0', 'template1'], [strtolower(trim($maintenanceDatabase))]);
        if (in_array(strtolower($db), $forbidden, true)) {
            $problems[] = "The target database [{$db}] is a system or maintenance database and cannot be replaced.";
        }
        // 63 bytes is Postgres's limit; libpq can read the rest as a connection string.
        if (strlen($db) > 63 || str_contains($db, '=') || str_contains($db, '://')) {
            $problems[] = "The target database name [{$db}] is not one the sync can use (over 63 bytes, or contains = or ://).";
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
            if (! self::isLocalAddress((string) $addr, $localHosts)) {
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
    private static function isLocalAddress(string $addr, array $localHosts): bool
    {
        foreach ($localHosts as $entry) {
            if (is_string($entry) && strcasecmp(trim($entry), $addr) === 0) {
                return true;
            }
        }

        // Not isLoopbackOrSocket('') here: a TCP address that came back empty proves nothing.
        return $addr !== '' && SyncGuard::isLoopbackOrSocket($addr);
    }
}
