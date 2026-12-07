<?php

namespace Mox3\Utils\DbSync\Postgres;

use Illuminate\Console\Command;
use Mox3\Utils\DbSync\AccessSettings;
use Throwable;

/**
 * Postgres path of db:sync-production. Skeleton: validates everything and
 * refuses before any process or connection is started.
 */
final class PostgresSync
{
    public function __construct(
        private readonly Command $command,
        private readonly bool $logDaysPassed,
    ) {}

    /** @param  array<string, mixed>  $rawConfig  the source connection config as Laravel holds it */
    public function run(string $sourceName, array $rawConfig): int
    {
        $dumpOnly = (bool) $this->command->option('dump-only');

        $problems = LocalGuard::productionProblems(
            (string) config('app.env'),
            (string) $this->command->getLaravel()->environment()
        );
        if ($problems !== []) {
            return $this->refuse($problems);
        }

        $problems = UnsupportedOptions::problems($this->command->option(), $this->logDaysPassed);
        if ($problems !== []) {
            return $this->refuse($problems);
        }

        if ($this->command->getLaravel()->configurationIsCached()) {
            return $this->refuse(['The configuration is cached. Run `php artisan config:clear` first: the <CONNECTION>_ACCESS settings are read with env(), which returns nothing when config is cached.']);
        }

        $problems = $this->configProblems($sourceName, $rawConfig);

        $targetName = (string) config('database.default');
        $targetRaw = null;
        if (! $dumpOnly) {
            $targetRaw = config("database.connections.{$targetName}");
            if (! is_array($targetRaw) || $this->driverOf($targetRaw) !== 'pgsql') {
                $problems[] = "The source connection [{$sourceName}] is Postgres, so the target (database.default = [{$targetName}]) must be a Postgres connection too.";
                $targetRaw = null;
            } else {
                array_push($problems, ...$this->configProblems($targetName, $targetRaw));
            }
        }

        if ($problems !== []) {
            return $this->refuse($problems);
        }

        $env = static fn (string $key, mixed $default = null): mixed => env($key, $default);
        $source = AccessSettings::fromConnection($sourceName, ConnectionConfig::parse($rawConfig), $env);
        if ($targetRaw !== null) {
            AccessSettings::fromConnection($targetName, ConnectionConfig::parse($targetRaw), $env);
        }

        $problems = [];
        if ($source->isSsh() && ($source->sshTarget === null || $source->sshTarget === '')) {
            $problems[] = "Connection [{$sourceName}] uses ssh access but no ssh target is set ({$this->prefix($sourceName)}SSH).";
        }
        if ($source->isTunnel()) {
            foreach (['SSH' => $source->sshTarget, 'TUNNEL_REMOTE' => $source->tunnelRemote, 'TUNNEL_LOCAL_PORT' => $source->tunnelLocalPort] as $suffix => $value) {
                if ($value === null || $value === '' || $value === 0) {
                    $problems[] = "Connection [{$sourceName}] uses tunnel access but {$this->prefix($sourceName)}{$suffix} is not set.";
                }
            }
        }
        if ($problems !== []) {
            return $this->refuse($problems);
        }

        $this->command->error('Postgres sync is not implemented yet.');

        return 1;
    }

    /** @return list<string> */
    private function configProblems(string $name, array $raw): array
    {
        try {
            return ConnectionConfig::problems($name, $raw);
        } catch (Throwable $e) {
            return ["Connection [{$name}] could not be read: ".$e->getMessage()];
        }
    }

    private function driverOf(array $raw): ?string
    {
        try {
            return (ConnectionConfig::parse($raw)['driver'] ?? null);
        } catch (Throwable) {
            return $raw['driver'] ?? null;
        }
    }

    private function prefix(string $connection): string
    {
        return strtoupper(str_replace('-', '_', $connection)).'_';
    }

    /** @param  list<string>  $problems */
    private function refuse(array $problems): int
    {
        foreach ($problems as $problem) {
            $this->command->error($problem);
        }

        return 1;
    }
}
