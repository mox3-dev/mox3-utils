<?php

namespace Mox3\Utils\DbSync\Postgres;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\LocalListener;
use Mox3\Utils\DbSync\SyncGuard;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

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
     * Why the program listening on the target's port may lead to another server, or null. Unlike
     * LocalListener::tunnelOn(), a port that cannot be checked is a problem.
     *
     * @param  ?string  $lsof  path of lsof, '' for not installed; null looks for it
     */
    public static function tunnelProblem(AccessSettings $target, ?string $lsof = null): ?string
    {
        $host = $target->effectiveHost();
        $port = $target->effectivePort();

        // To libpq localhost is TCP, on either loopback.
        $addresses = array_filter(strcasecmp($host, 'localhost') === 0 ? ['127.0.0.1', '::1'] : [$host], LocalListener::isHere(...));
        if ($addresses === []) {
            return null;
        }

        $lsof ??= (string) (new ExecutableFinder)->find('lsof', '', ['/usr/sbin', '/usr/bin', '/sbin']);
        if ($lsof === '') {
            return "Refusing to import: lsof is not installed, so the sync cannot tell whether {$host}:{$port} is a tunnel to another server. Install lsof.";
        }
        $listeners = self::listeners($lsof, $port);
        if ($listeners === null) {
            return "Refusing to import: lsof failed, so the sync cannot tell whether {$host}:{$port} is a tunnel to another server.";
        }

        foreach ($addresses as $address) {
            $tunnel = LocalListener::findTunnel($address, $listeners, self::commandLine(...));
            if ($tunnel !== null) {
                return "Refusing to import: {$tunnel} is listening on {$host}:{$port}, so the target may be a database on another server. Close it, or point the default connection at Postgres on this machine.";
            }
        }

        return null;
    }

    /** What listens on a port, as lsof -Fpcn tells it. Null: lsof could not say. */
    private static function listeners(string $lsof, int $port): ?string
    {
        try {
            $process = new Process([$lsof, '-nPw', "-iTCP:{$port}", '-sTCP:LISTEN', '-Fpcn'], timeout: 5);
            $process->run();
        } catch (Throwable) {
            return null;
        }

        // Exit 1 is also how lsof says that nothing listens; then it prints nothing.
        $nothing = $process->getExitCode() === 1 && trim($process->getOutput().$process->getErrorOutput()) === '';

        return $process->isSuccessful() || $nothing ? $process->getOutput() : null;
    }

    private static function commandLine(int $pid): string
    {
        try {
            $process = new Process(['ps', '-ww', '-o', 'args=', '-p', (string) $pid], timeout: 5);
            $process->run();

            return $process->getOutput();
        } catch (Throwable) {
            return ''; // lsof's own name for the process still counts
        }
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
