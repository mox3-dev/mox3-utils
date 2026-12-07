<?php

namespace Mox3\Utils\DbSync\Postgres;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\SshTunnel;

/** Opens the source's ssh tunnel. SshTunnel takes any listener on the local port for its own, so check first. */
final class Tunnel
{
    /** The caller closes it. */
    public static function open(AccessSettings $access): SshTunnel
    {
        if (! $access->isTunnel()) {
            throw new \LogicException('Tunnel::open() is only for tunnel access.');
        }

        $port = (int) $access->tunnelLocalPort;
        $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 1);
        if ($connection !== false) {
            fclose($connection);
            throw new \RuntimeException("The local tunnel port {$port} is already in use, so the sync could reach the wrong server. Close whatever uses it or choose another port.");
        }

        $tunnel = new SshTunnel((string) $access->sshTarget, (string) $access->tunnelRemote, $port);

        try {
            $tunnel->open();
        } catch (\Throwable $e) {
            $tunnel->close();
            throw $e;
        }

        return $tunnel;
    }
}
