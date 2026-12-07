<?php

namespace Mox3\Utils\DbSync;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** Is a local port really a tunnel or proxy to a database somewhere else? */
final class LocalListener
{
    /** Programs that listen here and hand the connection to another server. */
    private const TUNNELS = [
        'ssh', 'autossh', 'sshd', // sshd listens for a reverse (-R) forward
        'cloud-sql-proxy', 'session-manager-plugin', 'kubectl', 'cloudflared', 'tsh', 'pscale', 'flyctl', 'fly',
        'socat', 'stunnel', 'haproxy', 'proxysql', 'mysqlrouter',
    ];

    /** The tunnel listening at this address, for a message. Null: none, or it could not be identified. */
    public static function tunnelOn(string $host, int $port): ?string
    {
        if (! self::isHere($host)) {
            return null;
        }

        $lsof = (new ExecutableFinder)->find('lsof', 'lsof', ['/usr/sbin', '/usr/bin', '/sbin']);

        return self::findTunnel(
            $host,
            self::output([$lsof, '-nPw', "-iTCP:{$port}", '-sTCP:LISTEN', '-Fpcn']),
            static fn (int $pid): string => self::output(['ps', '-ww', '-o', 'args=', '-p', (string) $pid])
        );
    }

    /**
     * @param  string  $lsof  lsof -Fpcn output
     * @param  callable(int): string  $args  a process's command line, '' when unknown
     */
    public static function findTunnel(string $host, string $lsof, callable $args): ?string
    {
        $pid = 0;
        $command = '';
        foreach (explode("\n", $lsof) as $line) {
            $value = substr($line, 1);
            if (str_starts_with($line, 'p')) {
                $pid = (int) $value;
            } elseif (str_starts_with($line, 'c')) {
                $command = $value;
            } elseif (str_starts_with($line, 'n') && ! self::isOtherAddress($host, $value)) {
                $commandLine = trim($args($pid));
                $name = self::tunnelName($command) ?? self::tunnelName(explode(' ', $commandLine)[0]);
                if ($name !== null && ! ($name === 'ssh' && self::isLimaForward($commandLine))) {
                    return "{$name} (process {$pid})";
                }
            }
        }

        return null;
    }

    /** A TCP host on this machine, under any name. Not localhost, which is a socket to the mysql client. */
    public static function isHere(string $host): bool
    {
        if ($host === '' || $host[0] === '/' || strtolower($host) === 'localhost') {
            return false;
        }

        $address = gethostbyname($host);
        $own = [];
        foreach ((array) @net_get_interfaces() as $interface) {
            array_push($own, ...array_column($interface['unicast'] ?? [], 'address'));
        }

        return SyncGuard::isLoopbackOrSocket($address) || in_array($address, $own, true);
    }

    private static function tunnelName(string $command): ?string
    {
        $command = str_replace('_', '-', strtolower(basename(rtrim($command, ':'))));
        foreach (self::TUNNELS as $name) {
            // Also sshd-session and cloud-sql-proxy.linux.amd64, and names the system cut to 15 characters.
            if (preg_match('/^'.$name.'([-.]|$)/', $command) === 1 || (strlen($command) >= 15 && str_starts_with($name, $command))) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Lima, Colima and Rancher Desktop publish a VM's ports with the ssh control
     * master of the VM, whose title is its socket in the instance's directory.
     * Docker, OrbStack and Podman listen under their own names.
     */
    private static function isLimaForward(string $commandLine): bool
    {
        return preg_match('~^ssh: (/.+)/ssh\.sock \[mux\]$~', $commandLine, $m) === 1 && is_file($m[1].'/lima.yaml');
    }

    /** Certainly not reached at $host: another specific address. */
    private static function isOtherAddress(string $host, string $listener): bool
    {
        $address = trim((string) preg_replace('/:\d+$/', '', $listener), '[]');

        return filter_var($host, FILTER_VALIDATE_IP) && filter_var($address, FILTER_VALIDATE_IP)
            && ! in_array($address, ['0.0.0.0', '::'], true) && ! str_starts_with($address, '::ffff:')
            && inet_pton($address) !== inet_pton($host);
    }

    /** @param list<string> $command */
    private static function output(array $command): string
    {
        try {
            $process = new Process($command, timeout: 5);
            $process->run();

            return $process->getOutput();
        } catch (Throwable) {
            return '';
        }
    }
}
