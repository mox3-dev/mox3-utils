<?php

namespace Mox3\Utils\DbSync\Postgres;

use Illuminate\Support\ConfigurationUrlParser;

/**
 * Postgres-only helpers for a Laravel database connection config. The MySQL
 * path never calls these.
 */
final class ConnectionConfig
{
    /**
     * Resolve a `url` entry (postgres:// and postgresql:// map to driver
     * pgsql) into discrete keys.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function parse(array $config): array
    {
        return (new ConfigurationUrlParser)->parseConfiguration($config);
    }

    /**
     * Reasons this connection cannot be used as a sync endpoint. Empty = fine.
     *
     * @param  array<string, mixed>  $rawConfig  the config as Laravel holds it, before parse()
     * @return list<string>
     */
    public static function problems(string $name, array $rawConfig): array
    {
        $problems = [];

        foreach (['read', 'write'] as $key) {
            if (array_key_exists($key, $rawConfig)) {
                $problems[] = "Connection [{$name}] uses a [{$key}] key (read/write splitting); the sync cannot tell which server it would reach.";
            }
        }

        if (is_array($rawConfig['host'] ?? null)) {
            $problems[] = "Connection [{$name}] has an array of hosts; the sync needs exactly one host.";
        }

        $parsed = self::parse($rawConfig);
        $database = $parsed['database'] ?? null;
        if (! is_string($database) || trim($database) === '') {
            $problems[] = "Connection [{$name}] has no database name.";
        }

        return $problems;
    }
}
