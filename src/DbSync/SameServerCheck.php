<?php

namespace Mox3\Utils\DbSync;

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Asks two live connections whether they are the same server, however each is
 * reached: take a randomly named server-wide lock on the target, hold it, and
 * see whether the source can see it. No privileges and no writes needed, and
 * unlike server_uuid it works on MariaDB and cannot match a cloned server.
 */
final class SameServerCheck
{
    /**
     * @param  list<string>  $targetClient  client that reads SQL on stdin and stays connected until it closes
     * @param  string  $held  regex the client's output matches once the lock is held
     * @param  callable(): string  $askSource  output containing moxlock=1 (lock seen) or moxlock=0
     * @return bool|null null when it could not tell
     */
    public static function run(array $targetClient, string $lockSql, string $held, callable $askSource, int $timeout = 15): ?bool
    {
        $stdin = new InputStream;
        $client = new Process($targetClient, input: $stdin, timeout: null);

        try {
            $client->start();
            $stdin->write($lockSql."\n");
            // Polled, because waitUntil() does not notice an exit while stdin is open.
            $deadline = microtime(true) + $timeout;
            while (preg_match($held, $client->getOutput()) !== 1) {
                if (! $client->isRunning() || microtime(true) > $deadline) {
                    return null;
                }
                usleep(20_000);
            }

            $seen = preg_match('/\bmoxlock=([01])\b/', $askSource(), $m) === 1 ? $m[1] === '1' : null;

            // "Not seen" counts only if the lock was still held.
            return $seen === false && ! $client->isRunning() ? null : $seen;
        } catch (Throwable) {
            return null;
        } finally {
            $stdin->close();
            $client->stop(1); // disconnecting releases the lock
        }
    }
}
