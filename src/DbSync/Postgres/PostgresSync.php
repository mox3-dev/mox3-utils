<?php

namespace Mox3\Utils\DbSync\Postgres;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\SshTunnel;
use Mox3\Utils\DbSync\SyncGuard;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Postgres path of db:sync-production. run() first refuses whatever the configuration alone rules out, then
 * checks both servers, asks, dumps, restores into a staging database beside the live one, and swaps the two.
 */
final class PostgresSync
{
    /** Exit code of a process ended by Ctrl-C. */
    private const INTERRUPTED = 130;

    private readonly PgRunner $runner;

    private readonly PgBinaries $binaries;

    private ?Signals $signals = null;

    private ?SshTunnel $tunnel = null;

    private ?string $dumpFile = null;

    /** Only once the dump has been verified, or when a swap's outcome is unknown. */
    private bool $keepDump = false;

    public function __construct(
        private readonly Command $command,
        private readonly bool $logDaysPassed,
    ) {
        $this->runner = new PgRunner;
        $this->binaries = new PgBinaries($this->setting('bin_dir'), $this->runner);
    }

    /** @param  array<string, mixed>  $rawConfig  the source connection config as Laravel holds it */
    public function run(string $sourceName, array $rawConfig): int
    {
        $dumpOnly = (bool) $this->command->option('dump-only');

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
        $target = null;
        if ($targetRaw !== null) {
            $target = AccessSettings::fromConnection($targetName, ConnectionConfig::parse($targetRaw), $env);
        }

        $problems = $this->accessProblems($sourceName, $source);
        if ($target !== null) {
            array_push($problems, ...$this->targetProblems($source, $target));
        }
        if ($problems !== []) {
            return $this->refuse($problems);
        }

        return $this->guarded($target !== null, fn (): int => $target === null
            ? $this->dumpOnly($source)
            : $this->import($source, $target, $targetName));
    }

    /**
     * Run the sync with signal handling, error reporting and cleanup around it.
     *
     * @param  callable(): int  $sync
     */
    private function guarded(bool $import, callable $sync): int
    {
        $this->signals = Signals::install($this->runner->interrupt(...));

        try {
            return $sync();
        } catch (SwapUnknown $e) {
            $this->keepDump = true;
            $this->error($e->getMessage());

            return 1;
        } catch (Throwable $e) {
            return $this->failed($e, $import);
        } finally {
            $this->closeTunnel();
            $this->finishDumpFile();
            $this->signals->restore();
        }
    }

    /** Everything that lands here happened before the swap. */
    private function failed(Throwable $e, bool $import): int
    {
        $interrupted = $e instanceof Interrupted || $this->runner->interrupted();

        if (! $e instanceof Interrupted) {
            $this->error($e->getMessage());
        }
        $state = array_filter([$interrupted ? 'Interrupted.' : '', $import ? 'The local database was not changed.' : '']);
        if ($state !== []) {
            $this->error(implode(' ', $state));
        }

        return $interrupted ? self::INTERRUPTED : 1;
    }

    private function dumpOnly(AccessSettings $source): int
    {
        $client = $this->connect($source);
        $facts = $client->facts();
        $remote = $source->isSsh() ? $client->remoteVersions()['pg_dump'] : null;
        $set = $this->binaries->atLeast(max((int) $facts['major'], $remote ?? 0));

        if (! $this->passes(Preflight::dumpOnly($facts, self::clients($set, $remote), $source))) {
            return 1;
        }

        $this->command->table(['Setting', 'Value'], [
            ['Source', OutputFormatter::escape($source->describe())],
            ['Destination', 'none (dump only, writes a file)'],
            ['Data only', $this->option('data-only') ? 'yes' : 'no'],
        ]);
        $this->dump($client, $source, $set);

        return 0;
    }

    private function import(AccessSettings $source, AccessSettings $target, string $targetName): int
    {
        $admin = new LocalAdmin($this->adminLogin(PgEndpoint::fromAccess($target)), $this->binaries, $this->runner);

        // Local first: what is wrong here shows before production is contacted.
        $local = $admin->facts($target->database);

        $client = $this->connect($source);
        $facts = $client->facts();
        $remote = $source->isSsh() ? $client->remoteVersions()['pg_dump'] : null;
        $set = $this->binaries->forMajor((int) $local['major']);

        $preflight = Preflight::import($facts, $local, self::clients($set, $remote), $source, self::localHosts());
        if (! $this->passes($preflight)) {
            return 1;
        }

        $this->summary($source, $target, $local, $preflight);
        if (! $this->option('force') && ! $this->confirmed($source, $target, $local)) {
            $this->info('Cancelled.');

            return 0;
        }

        $this->dump($client, $source, $set);
        if ($this->option('backup')) {
            $this->backup($admin, $target, $local, $set);
        }

        $staging = $admin->stage($target->database, $facts, $local);
        $this->replace($admin, $staging, $target, $targetName, $facts, $set);

        return 0;
    }

    /**
     * Fill the staging database, check it and put it in place.
     *
     * @param  array<string, mixed>  $facts  of the source
     */
    private function replace(LocalAdmin $admin, Staging $staging, AccessSettings $target, string $targetName, array $facts, PgBinarySet $set): void
    {
        try {
            $this->info("Restoring into {$staging->name}");
            $admin->restore($staging, (string) $this->dumpFile, $set);
            $admin->checkInventory($staging, $facts['inventory'], $facts['major'] < 17);
            $admin->checkLogin($staging, PgEndpoint::fromAccess($target));

            DB::purge($targetName);
            // Again: a tunnel may have opened on the target's port since the start.
            $tunnel = LocalGuard::tunnelProblem($target);
            if ($tunnel !== null) {
                throw new \RuntimeException($tunnel);
            }
            // The last chance to stop: the swap itself runs to its end. After the check, because Ctrl-C
            // also ends the lsof it runs, which looks like no tunnel.
            $this->runner->throwIfInterrupted();
            $admin->swap($staging);
        } catch (SwapUnknown $e) {
            throw $e;
        } catch (Throwable $e) {
            $this->warn($admin->discard($staging));
            throw $e;
        }

        $this->warn($admin->dropOld($staging));
        $this->info("Import complete into '{$staging->live}'.");
    }

    /** Opens the tunnel if there is one. */
    private function connect(AccessSettings $source): SourceClient
    {
        $this->openTunnel($source);

        return new SourceClient($source, $this->binaries, $this->runner);
    }

    private function openTunnel(AccessSettings $source): void
    {
        if (! $source->isTunnel()) {
            return;
        }

        $this->info("Opening SSH tunnel {$source->sshTarget} to {$source->tunnelRemote} (local :{$source->tunnelLocalPort})");
        try {
            $this->tunnel = Tunnel::open($source);
        } finally {
            $this->runner->throwIfInterrupted();
        }
    }

    private function closeTunnel(): void
    {
        $this->tunnel?->close();
        $this->tunnel = null;
    }

    private function dump(SourceClient $client, AccessSettings $source, PgBinarySet $set): void
    {
        $this->dumpFile = DumpFile::create(self::exports(), $source->database);
        $this->info("Dumping {$source->database} to {$this->dumpFile}");

        $client->dump($this->dumpFile, (bool) $this->option('data-only'), $set->pgDump());
        $this->closeTunnel();
        DumpFile::verify($this->runner, $set->pgRestore(), $this->dumpFile);

        $this->keepDump = $this->option('dump-only') || $this->option('keep-dump');
    }

    private function finishDumpFile(): void
    {
        if ($this->dumpFile === null || ! is_file($this->dumpFile)) {
            return;
        }
        if ($this->keepDump) {
            $this->info("Dump kept at: {$this->dumpFile}");
        } elseif (! @unlink($this->dumpFile)) {
            $this->warn("Could not delete the dump file {$this->dumpFile}");
        }
    }

    /** @param  array<string, mixed>  $local */
    private function backup(LocalAdmin $admin, AccessSettings $target, array $local, PgBinarySet $set): void
    {
        if ($local['database'] === null) {
            $this->info("No backup: there is no local database '{$target->database}' yet.");

            return;
        }

        $file = DumpFile::create(self::exports(), $target->database, '_backup');
        $this->info("Backing up '{$target->database}'");
        try {
            $admin->backup($target->database, $file, $set);
        } catch (Throwable $e) {
            @unlink($file);
            throw $e;
        }
        $this->info("Backup kept at: {$file}");
    }

    /** @param  array<string, mixed>  $local */
    private function confirmed(AccessSettings $source, AccessSettings $target, array $local): bool
    {
        $question = $local['database'] === null
            ? "This creates the database '{$target->database}'. Proceed?"
            : "This ERASES the target database '{$target->database}' and replaces it. Proceed?";

        // A signal at the prompt ends the process on the spot, so leave nothing open.
        $this->closeTunnel();
        $this->runner->throwIfInterrupted();
        $yes = $this->signals->withDefaults(fn (): bool => $this->command->confirm(OutputFormatter::escape($question)));
        $this->runner->throwIfInterrupted();

        if ($yes) {
            $this->openTunnel($source);
        }

        return $yes;
    }

    /** @param  array<string, mixed>  $local */
    private function summary(AccessSettings $source, AccessSettings $target, array $local, PreflightResult $preflight): void
    {
        $exists = $local['database'] !== null;
        $connections = array_map(
            static fn (array $c): string => sprintf('pid %s (%s)', $c['pid'], implode(', ', array_filter([$c['user'], $c['application']]))),
            $local['connections'],
        );
        $backup = match (true) {
            ! $this->option('backup') => 'no',
            $exists => 'yes',
            default => 'no (there is no local database yet)',
        };

        $rows = [
            'Source' => $source->describe(),
            'Destination' => $target->describe().($exists ? '  (replaced)' : '  (created)'),
            'Backup' => $backup,
            'Warnings' => $preflight->warnings === [] ? 'none' : count($preflight->warnings).' (above)',
            'Local connections to close' => $connections === [] ? 'none' : implode("\n", $connections),
        ];
        $this->command->table(['Setting', 'Value'], array_map(
            static fn (string $name, string $value): array => [$name, OutputFormatter::escape($value)],
            array_keys($rows),
            $rows,
        ));
    }

    /** Print what the preflight found. */
    private function passes(PreflightResult $result): bool
    {
        foreach ($result->problems as $problem) {
            $this->error($problem);
        }
        foreach ($result->warnings as $warning) {
            $this->warn($warning);
        }

        return $result->ok();
    }

    /** @return array<string, ?int> */
    private static function clients(?PgBinarySet $set, ?int $remoteDump): array
    {
        return array_fill_keys(['psql', 'pg_dump', 'pg_restore'], $set?->major) + ['remote_pg_dump' => $remoteDump];
    }

    /** The target's server, always. Only the login is configurable. */
    private function adminLogin(PgEndpoint $app): PgEndpoint
    {
        $admin = $app->withDatabase($this->maintenanceDatabase());
        $username = $this->setting('admin_username');

        return $username === '' ? $admin : $admin->withCredentials($username, $this->setting('admin_password'));
    }

    private function maintenanceDatabase(): string
    {
        $name = $this->setting('maintenance_database');

        return $name === '' ? 'postgres' : $name;
    }

    /** A published config replaces the whole postgres array, so any key may be missing. */
    private function setting(string $key): string
    {
        $settings = config('mox3-utils.postgres');

        return is_array($settings) ? (string) ($settings[$key] ?? '') : '';
    }

    /** @return list<string> */
    private static function localHosts(): array
    {
        return array_values((array) config('mox3-utils.local_hosts', []));
    }

    private static function exports(): string
    {
        return storage_path('app/exports');
    }

    /** @return list<string> */
    private function accessProblems(string $sourceName, AccessSettings $source): array
    {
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

        return $problems;
    }

    /** @return list<string> */
    private function targetProblems(AccessSettings $source, AccessSettings $target): array
    {
        $problems = LocalGuard::configProblems($target, self::localHosts(), $this->maintenanceDatabase());
        $refusals = [
            SyncGuard::overwriteRefusal($source, $target, [[$source->database, $target->database]]),
            LocalGuard::tunnelProblem($target),
        ];

        return [...$problems, ...array_values(array_filter($refusals))];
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
            $this->error($problem);
        }

        return 1;
    }

    private function option(string $name): mixed
    {
        return $this->command->option($name);
    }

    private function info(string $message): void
    {
        $this->command->info(OutputFormatter::escape($message));
    }

    private function warn(?string $message): void
    {
        if ($message !== null) {
            $this->command->warn(OutputFormatter::escape($message));
        }
    }

    private function error(string $message): void
    {
        $this->command->error(OutputFormatter::escape($message));
    }
}
