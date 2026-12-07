<?php

namespace Mox3\Utils\DbSync;

/**
 * The checks that keep a sync from erasing production or a remote database.
 * Each returns the reason to refuse, or null. They look only at settings, so
 * they run before any tunnel or process, and --force never skips them.
 */
final class SyncGuard
{
    public static function productionRefusal(string ...$environments): ?string
    {
        foreach ($environments as $environment) {
            if (in_array(strtolower(trim($environment)), ['production', 'prod'], true)) {
                return "db:sync-production does not run in a production app (environment '{$environment}').";
            }
        }

        return null;
    }

    /** @param array<mixed> $localHosts config mox3-utils.local_hosts */
    public static function localTargetRefusal(AccessSettings $target, array $localHosts): ?string
    {
        if (! $target->isDirect()) {
            return "Refusing to import: the default connection uses '{$target->access}' access, so it is not a local database. To replace a remote database use --push-remote.";
        }

        $host = $target->effectiveHost();
        if (self::isLoopbackOrSocket($host)) {
            return null;
        }

        foreach ($localHosts as $localHost) {
            if (is_string($localHost) && strcasecmp($localHost, $host) === 0) {
                return null;
            }
        }

        return "Refusing to import: the default connection's host '{$host}' is not local. If it is a database on this machine (a Docker or Sail service name), add it to mox3-utils.local_hosts.";
    }

    /**
     * Always 'production' and 'prod', plus the configured names. Case is ignored.
     *
     * @param array<mixed> $configured config mox3-utils.production_connections
     */
    public static function isProductionConnection(string $connection, array $configured): bool
    {
        foreach (['production', 'prod', ...array_values($configured)] as $name) {
            if (is_string($name) && strcasecmp(trim($name), trim($connection)) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $allowed config mox3-utils.push_remote_targets
     * @param array<mixed> $production config mox3-utils.production_connections
     */
    public static function pushTargetRefusal(string $connection, array $allowed, array $production = []): ?string
    {
        if (self::isProductionConnection($connection, $production)) {
            return "Refusing to push: '{$connection}' is a production connection. Nothing overrides this.";
        }

        return in_array($connection, $allowed, true)
            ? null
            : "--push-remote is off for '{$connection}'. To allow erasing that database, add '{$connection}' to mox3-utils.push_remote_targets.";
    }

    /**
     * Would any job drop a database this run reads from?
     *
     * @param list<array{0:string, 1:string}> $pairs
     */
    public static function overwriteRefusal(AccessSettings $source, AccessSettings $target, array $pairs): ?string
    {
        if (self::shareLocalPort($source, $target)) {
            return "Refusing to import: source and target both use local port {$target->effectivePort()}, so the target could be the source's server. Give the tunnel its own TUNNEL_LOCAL_PORT.";
        }

        $database = self::sharedDatabase($pairs);
        if ($database !== null && self::sameServer($source, $target)) {
            return "Refusing to overwrite '{$database}' with itself (source and target resolve to the same endpoint).";
        }

        return null;
    }

    /** A push target may not be on this server at all, whatever the database names. $anyPort: the other is not MySQL, so only hosts compare. */
    public static function pushServerRefusal(AccessSettings $target, string $connection, AccessSettings $protected, bool $anyPort = false): ?string
    {
        if (self::sameServer($target, $protected, $anyPort) || self::shareLocalPort($target, $protected)) {
            return "Refusing to push: the target is on the same server as '{$connection}', or uses the same local port. Nothing on that server may be a push target.";
        }

        return null;
    }

    /**
     * First target name that is also a source name. Case is ignored because
     * some servers ignore it.
     *
     * @param list<array{0:string, 1:string}> $pairs
     */
    public static function sharedDatabase(array $pairs): ?string
    {
        $sources = array_map(static fn (array $p): string => strtolower($p[0]), $pairs);
        foreach ($pairs as [, $target]) {
            if (in_array(strtolower($target), $sources, true)) {
                return $target;
            }
        }

        return null;
    }

    public static function isLoopbackOrSocket(string $host): bool
    {
        if ($host === '' || strtolower($host) === 'localhost') {
            return true;
        }
        if ($host[0] === '/') {
            return ! str_contains($host, ',');
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return str_starts_with($host, '127.');
        }

        return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && inet_pton($host) === inet_pton('::1');
    }

    /** A tunnel's local port that the other end also connects to: one of them reaches the wrong server. */
    private static function shareLocalPort(AccessSettings $a, AccessSettings $b): bool
    {
        if ($a->isSsh() || $b->isSsh() || ! ($a->isTunnel() || $b->isTunnel())) {
            return false;
        }

        $sameTunnel = $a->isTunnel() && $b->isTunnel()
            && $a->sshTarget === $b->sshTarget && $a->tunnelRemote === $b->tunnelRemote;

        return ! $sameTunnel
            && $a->effectivePort() === $b->effectivePort()
            && self::isLoopbackOrSocket($a->effectiveHost())
            && self::isLoopbackOrSocket($b->effectiveHost());
    }

    private static function sameServer(AccessSettings $a, AccessSettings $b, bool $anyPort = false): bool
    {
        foreach (self::places($a) as [$hostA, $portA]) {
            foreach (self::places($b) as [$hostB, $portB]) {
                if ($hostA === $hostB && ($anyPort || $portA === $portB || $portA === null || $portB === null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Where a database server may be, as [host, port] (null: any port). Loopback
     * seen from the far side of ssh or a tunnel is that server, not this machine.
     *
     * @return list<array{0:string, 1:?int}>
     */
    private static function places(AccessSettings $s): array
    {
        // A loopback ssh host may be a forwarded VM, so it only equals itself.
        $server = strtolower((string) preg_replace('/^.*@/', '', (string) $s->sshTarget));

        if ($s->isTunnel()) {
            [$host, $port] = array_pad(explode(':', strtolower(trim((string) $s->tunnelRemote)), 2), 2, '3306');

            return [[self::isLoopbackOrSocket($host) ? $server : $host, (int) $port]];
        }

        $host = strtolower(trim($s->host));
        if ($s->isSsh()) {
            return self::isLoopbackOrSocket($host) ? [[$server, null]] : [[$server, null], [$host, $s->port]];
        }

        return [[self::isLoopbackOrSocket($host) ? 'this machine' : $host, $s->port]];
    }
}
