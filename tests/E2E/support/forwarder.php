<?php

// TCP forwarder standing in for `ssh -N -L`: forwarder.php <localPort> <remoteHost> <remotePort>
// Listens on 127.0.0.1 only and exits when its parent goes away.

[, $localPort, $remoteHost, $remotePort] = $argv;

$server = @stream_socket_server("tcp://127.0.0.1:{$localPort}", $errno, $error);
if ($server === false) {
    fwrite(STDERR, "bind [127.0.0.1]:{$localPort}: {$error}\n");
    exit(255);
}

$parent = posix_getppid();
$streams = []; // id => stream
$peers = [];   // id => id on the other side

while (posix_getppid() === $parent) {
    $read = [$server, ...array_values($streams)];
    $write = $except = null;
    if (@stream_select($read, $write, $except, 1) === false) {
        continue;
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = @stream_socket_accept($server, 0);
            if ($client === false) {
                continue;
            }
            $remote = @stream_socket_client("tcp://{$remoteHost}:{$remotePort}", $errno, $error, 5);
            if ($remote === false) {
                fclose($client);

                continue;
            }
            $streams[(int) $client] = $client;
            $streams[(int) $remote] = $remote;
            $peers[(int) $client] = (int) $remote;
            $peers[(int) $remote] = (int) $client;

            continue;
        }

        $id = (int) $stream;
        if (! isset($streams[$id])) {
            continue; // closed with its peer earlier in this round
        }
        $peer = $peers[$id];
        $data = @fread($stream, 8192);
        $ok = $data !== false && $data !== '';
        while ($ok && $data !== '') {
            $written = @fwrite($streams[$peer], $data);
            $ok = $written !== false && $written > 0;
            $data = $ok ? substr($data, $written) : '';
        }
        if (! $ok) {
            fclose($streams[$id]);
            fclose($streams[$peer]);
            unset($streams[$id], $streams[$peer], $peers[$id], $peers[$peer]);
        }
    }
}
