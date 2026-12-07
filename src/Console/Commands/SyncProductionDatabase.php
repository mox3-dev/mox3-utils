<?php

namespace Mox3\Utils\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\DatabaseTargets;
use Mox3\Utils\DbSync\LocalListener;
use Mox3\Utils\DbSync\MysqlOptionFile;
use Mox3\Utils\DbSync\PdoIntrospector;
use Mox3\Utils\DbSync\Postgres\ConnectionConfig;
use Mox3\Utils\DbSync\Postgres\PostgresSync;
use Mox3\Utils\DbSync\SameServerCheck;
use Mox3\Utils\DbSync\ShellCommands;
use Mox3\Utils\DbSync\SourceIntrospector;
use Mox3\Utils\DbSync\SshIntrospector;
use Mox3\Utils\DbSync\SshTunnel;
use Mox3\Utils\DbSync\StdinCommand;
use Mox3\Utils\DbSync\SyncGuard;
use Mox3\Utils\DbSync\TrimPlan;
use Mox3\Utils\DbSync\TrimPlanner;
use Mox3\Utils\DbSync\TrimSpec;
use PDO;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class SyncProductionDatabase extends Command
{
    protected $signature = 'db:sync-production
                            {--source-connection=production : Laravel connection for the SOURCE (remote) DB}
                            {--target-connection= : Target connection for --push-remote (e.g. staging)}
                            {--dump-only : Mode 1 — dump to a file, touch no database}
                            {--push-remote : Mode 3 — import into --target-connection instead of local}
                            {--keep-dump : Keep the dump file after import}
                            {--backup : Back up the destination DB before overwriting it}
                            {--data-only : Dump data only (skip CREATE TABLE structure)}
                            {--strip-foreign-keys : Drop FK constraints during import (for MySQL 8.4+/9.x targets that reject legacy FKs referencing non-unique columns)}
                            {--databases=* : Sync multiple databases (repeatable or comma-separated). Each item is a DB name, or source:target to rename the target. Overrides the connection database.}
                            {--trim-logs : Dump configured log tables filtered to the last --log-days days instead of in full (config mox3-utils.trim_tables + --trim-table). Works over direct/tunnel/ssh access.}
                            {--log-days=30 : Retention window in days for --trim-logs}
                            {--trim-table=* : Ad-hoc trim override table:column (table may be db.table). Repeatable; wins over config.}
                            {--read-only-source : Dump with a source login that has only SELECT and SHOW VIEW: leave events, routines and triggers out of the dump (config mox3-utils.read_only_source sets the default)}
                            {--force : Skip the destructive-action confirmation}';

    protected $description = 'Dump a remote MySQL or Postgres database and optionally import it into a local (or, for MySQL, remote) target.';

    /** @var list<string> Temp files to remove on completion. */
    private array $tempFiles = [];

    /** @var array<string, SshTunnel> Open tunnels to close on completion. */
    private array $tunnels = [];

    public function handle(): int
    {
        // Both: --env changes the detected environment but not config('app.env').
        $refusal = SyncGuard::productionRefusal((string) config('app.env'), (string) $this->laravel->environment());
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $dumpOnly = (bool) $this->option('dump-only');
        $pushRemote = (bool) $this->option('push-remote');

        if ($dumpOnly && $pushRemote) {
            $this->error('--dump-only and --push-remote cannot be combined.');

            return self::FAILURE;
        }

        if ($this->option('trim-logs') && (int) $this->option('log-days') < 1) {
            $this->error('--log-days must be at least 1.');

            return self::FAILURE;
        }

        $sourceName = (string) $this->option('source-connection');
        $sourceRaw = config("database.connections.{$sourceName}");
        if (is_array($sourceRaw) && $this->isPostgresConfig($sourceRaw)) {
            return (new PostgresSync($this, $this->input->hasParameterOption('--log-days')))->run($sourceName, $sourceRaw);
        }

        $source = $this->resolveSettings($sourceName);
        if ($source === null) {
            return self::FAILURE;
        }

        $target = null;
        if (! $dumpOnly) {
            $target = $this->resolveTarget($pushRemote);
            if ($target === null) {
                return self::FAILURE;
            }
        }

        try {
            $pairs = $this->databasePairs($source, $target);
            $protected = $pushRemote ? $this->protectedServers($source) : [];
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Every job is checked before the first one runs.
        $refusal = $target === null ? null : SyncGuard::overwriteRefusal($source, $target, $pairs);
        if ($target !== null && ! $pushRemote) {
            $refusal ??= $this->tunnelRefusal($target);
        }
        foreach ($protected as [$name, $server, $mysql]) {
            $refusal ??= SyncGuard::pushServerRefusal($target, $name, $server, ! $mysql);
        }
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $this->printSummary($source, $target, $dumpOnly, $pairs);

        if (! $dumpOnly && ! $this->option('force')) {
            $targets = implode(', ', array_map(static fn (array $p): string => "'{$p[1]}'", $pairs));
            if (! $this->confirm("This ERASES the target database(s) {$targets} and replaces them. Proceed?")) {
                $this->info('Cancelled.');

                return self::SUCCESS;
            }
        }

        // Tunnels depend only on the endpoint, not the database, so open once.
        try {
            $this->openTunnelIfNeeded($source);
            if ($target !== null) {
                $this->openTunnelIfNeeded($target);

                $safe = $pushRemote
                    ? $this->confirmPushIsSafe($source, $target, $pairs, $protected)
                    : $this->confirmDifferentServers($source, $target, $pairs);
                if (! $safe) {
                    return self::FAILURE;
                }
            }

            $results = [];
            $anyFailed = false;

            foreach ($pairs as [$srcDb, $tgtDb]) {
                $jobSource = $source->withDatabase($srcDb);
                $jobTarget = $target?->withDatabase($tgtDb);

                try {
                    $this->syncOne($jobSource, $jobTarget, $dumpOnly);
                    $results[] = [$srcDb, $tgtDb, 'ok'];
                } catch (Throwable $e) {
                    $anyFailed = true;
                    $this->error("[{$srcDb}] failed: ".$e->getMessage());
                    $results[] = [$srcDb, $tgtDb, 'FAILED — '.$e->getMessage()];
                }
            }

            if (count($pairs) > 1 || $anyFailed) {
                $this->printResults($results, $dumpOnly);
            }

            return $anyFailed ? self::FAILURE : self::SUCCESS;
        } finally {
            $this->closeInfra();
        }
    }

    /** True when the connection resolves to driver pgsql. Never throws: an odd url stays on the MySQL path. */
    private function isPostgresConfig(array $config): bool
    {
        try {
            $driver = ConnectionConfig::parse($config)['driver'] ?? null;
        } catch (Throwable) {
            $driver = $config['driver'] ?? null;
        }

        return $driver === 'pgsql';
    }

    /**
     * Resolve the ordered [sourceDb, targetDb] jobs. With --databases, each
     * entry overrides both sides (target defaults to the source name). Without
     * it, a single job derived from each connection's configured database —
     * exactly the pre-existing single-DB behavior.
     *
     * @return list<array{0:string, 1:string}>
     */
    private function databasePairs(AccessSettings $source, ?AccessSettings $target): array
    {
        $pairs = DatabaseTargets::parse((array) $this->option('databases'));
        if ($pairs !== []) {
            return $pairs;
        }

        return [[$source->database, $target?->database ?? $source->database]];
    }

    /** A local import's target port may really lead to another server. Again before the drop. */
    private function tunnelRefusal(AccessSettings $target): ?string
    {
        $tunnel = LocalListener::tunnelOn($target->effectiveHost(), $target->effectivePort());

        return $tunnel === null ? null : "Refusing to import: {$tunnel} is listening on {$target->effectiveHost()}:{$target->effectivePort()}, so the target may be a database on another server. Close it, or point the default connection at MySQL on this machine.";
    }

    /**
     * Settings cannot show every way two connections reach one server, so before
     * a local import dumps or drops, ask the source and each production server
     * that is remote, and any source that has a database of the target's name.
     * No answer only warns: an unreachable server must not stop local work. (A
     * push has its own, stricter check.)
     *
     * @param list<array{0:string, 1:string}> $pairs
     */
    private function confirmDifferentServers(AccessSettings $source, AccessSettings $target, array $pairs): bool
    {
        $database = SyncGuard::sharedDatabase($pairs);
        try {
            $servers = $this->protectedServers($source);
        } catch (InvalidArgumentException $e) {
            $this->warn('Could not read the production connections: '.$e->getMessage());
            $servers = [[(string) $this->option('source-connection'), $source, true]];
        }

        $asked = [];
        foreach ($servers as $i => [$name, $server, $mysql]) {
            $isSource = $i === 0;
            $place = $server->identity().($server->isTunnel() ? " {$server->sshTarget}" : '');
            if (! $mysql || isset($asked[$place]) || ! (($isSource && $database !== null) || $this->isRemote($server))) {
                continue;
            }
            $asked[$place] = true;

            try {
                if (! $isSource) {
                    if ($server->isTunnel() && $server->effectivePort() === $target->effectivePort()) {
                        throw new RuntimeException("Its tunnel would use the target's port.");
                    }
                    $this->openTunnelIfNeeded($server, true);
                }
                $same = $this->sameLiveServer($server, $target, ! $isSource, 10);
            } catch (Throwable $e) {
                $same = null;
                $this->warn($e->getMessage());
            }

            if ($same === true) {
                $this->error($isSource && $database !== null
                    ? "Refusing to overwrite '{$database}' with itself (source and target are the same server)."
                    : "Refusing to import: the target is the same server as '{$name}', so it is not a local database.");

                return false;
            }

            if ($same === null) {
                $this->warn("Could not confirm that the target is a different server from '{$name}'. Continuing, because the target is local.");
            }
        }

        return true;
    }

    private function isRemote(AccessSettings $server): bool
    {
        $host = $server->effectiveHost();

        return ! $server->isDirect()
            || LocalListener::tunnelOn($host, $server->effectivePort()) !== null
            || (SyncGuard::localTargetRefusal($server, (array) config('mox3-utils.local_hosts', [])) !== null && ! LocalListener::isHere($host));
    }

    /**
     * The servers an import may not touch: the source's and each production
     * connection's. Unlike the source, a production connection may be one only
     * Laravel uses, so its url and read/write hosts count too.
     *
     * @return list<array{0:string, 1:AccessSettings, 2:bool}> name, settings, can be asked live
     */
    private function protectedServers(AccessSettings $source): array
    {
        $servers = [[(string) $this->option('source-connection'), $source, true]];

        foreach ((array) config('database.connections') as $name => $config) {
            $name = (string) $name;
            if (! is_array($config) || ! SyncGuard::isProductionConnection($name, (array) config('mox3-utils.production_connections'))) {
                continue;
            }

            $config = (new ConfigurationUrlParser)->parseConfiguration($config);
            $mysql = in_array($config['driver'] ?? null, ['mysql', 'mariadb'], true);
            $hosts = array_unique(array_filter(Arr::flatten([
                $config['host'] ?? null,
                data_get($config, 'read.host'), data_get($config, 'read.*.host'),
                data_get($config, 'write.host'), data_get($config, 'write.*.host'),
            ]), is_string(...)));

            foreach ($hosts === [] && $mysql ? ['127.0.0.1'] : $hosts as $host) {
                $settings = AccessSettings::fromConnection(
                    $name,
                    ['host' => $host] + $config,
                    static fn (string $key, mixed $default = null): mixed => env($key, $default)
                );
                if (serialize($settings) !== serialize($source)) {
                    $servers[] = [$name, $settings, $mysql];
                }
            }
        }

        return $servers;
    }

    /**
     * The last checks before a push dumps or drops anything: the target is not a
     * protected server however it is reached, and every database in the way says
     * itself that it may be erased.
     *
     * @param list<array{0:string, 1:string}> $pairs
     * @param list<array{0:string, 1:AccessSettings, 2:bool}> $protected
     */
    private function confirmPushIsSafe(AccessSettings $source, AccessSettings $target, array $pairs, array $protected): bool
    {
        foreach ($protected as [$name, $server, $live]) {
            if (! $live) {
                continue;
            }

            $why = '';
            try {
                $this->openTunnelIfNeeded($server);
                $same = $this->sameLiveServer($server, $target, true);
            } catch (Throwable $e) {
                $same = null;
                $why = ' '.$e->getMessage();
            }

            if ($same !== false) {
                $this->error($same === true
                    ? "Refusing to push: the target is the same server as '{$name}'. Nothing on that server may be a push target."
                    : "Refusing to push: could not confirm that the target is a different server from '{$name}'.{$why}");

                return false;
            }
        }

        $unmarked = [];
        foreach (array_unique(array_column($pairs, 1)) as $database) {
            $state = $this->pushTargetState($target->withDatabase($database));
            if ($state === null) {
                $this->error("Refusing to push: target database '{$database}' could not be read.");

                return false;
            }
            if ($state === 'unmarked') {
                $unmarked[] = $database;
            }
        }

        if ($unmarked !== []) {
            $this->error('Refusing to push: the target has data and is not marked as safe to erase: '.$target->describe());
            $this->warn('ONLY if everything in it is safe to erase, run this there once:');
            foreach ($unmarked as $database) {
                $this->line(ShellCommands::createMarkerSql($database));
            }

            return false;
        }

        foreach (array_unique(array_column($pairs, 0)) as $database) {
            try {
                $marked = preg_match('/\bmoxmarker=[1-9]/', $this->querySource($source, ShellCommands::holdsMarkerSql($database))) === 1;
            } catch (Throwable) {
                $marked = false; // only a warning; a source that does not answer fails at the dump
            }
            if ($marked) {
                $this->warn("WARNING: source database '{$database}' holds ".ShellCommands::MARKER.', so a push could erase it. If it is production, drop that table now.');
            }
        }

        return true;
    }

    /** @return 'empty'|'marked'|'unmarked'|null null when it could not be read */
    private function pushTargetState(AccessSettings $target): ?string
    {
        try {
            $output = $this->queryTarget($target, "SELECT CONCAT('moxcontents=', ".ShellCommands::contentsSql($target->database).')');
        } catch (Throwable) {
            return null;
        }
        if (preg_match('/\bmoxcontents=(\d+)\b/', $output, $m) !== 1) {
            return null;
        }
        if ((int) $m[1] === 0) {
            return 'empty';
        }

        try {
            $this->queryTarget($target, ShellCommands::markerProofSql($target->database));

            return 'marked';
        } catch (Throwable) {
            return 'unmarked';
        }
    }

    private function queryTarget(AccessSettings $target, string $sql, ?float $timeout = null): string
    {
        return $this->runShellCapture(sprintf(
            '%s --defaults-extra-file=%s %s --connect-timeout=10 --skip-force -N -B -e %s',
            escapeshellarg($this->binary('mysql')),
            escapeshellarg($this->optionFileFor($target)),
            $this->endpointOptions($target),
            escapeshellarg($sql)
        ), 'target check', $timeout);
    }

    /** @return bool|null null when the servers could not tell */
    private function sameLiveServer(AccessSettings $source, AccessSettings $target, bool $pinEndpoint = false, ?float $timeout = null): ?bool
    {
        $lock = 'mox3_sync_'.bin2hex(random_bytes(12));

        return SameServerCheck::run(
            [
                $this->binary('mysql'), '--defaults-extra-file='.$this->optionFileFor($target),
                ...ShellCommands::endpointArgs($target->effectiveHost(), $target->effectivePort()),
                '--connect-timeout=10', '--unbuffered', '-N', '-B',
            ],
            "SELECT CONCAT('moxheld=', GET_LOCK('{$lock}', 0));",
            '/\bmoxheld=1\b/',
            function () use ($source, $lock, $pinEndpoint, $timeout): string {
                $sql = "SELECT CONCAT('moxlock=', IS_USED_LOCK('{$lock}') IS NOT NULL)";

                // Pinned: the configured server, whatever ~/.my.cnf says.
                return $pinEndpoint && ! $source->isSsh() ? $this->queryTarget($source, $sql, $timeout) : $this->querySource($source, $sql, $timeout);
            }
        );
    }

    private function querySource(AccessSettings $source, string $sql, ?float $timeout = null): string
    {
        $command = $source->isSsh()
            ? ShellCommands::sshQueryCommand((string) $source->sshTarget, $source->username, $source->password, $sql)
            : sprintf(
                '%s --defaults-extra-file=%s -N -B -e %s',
                escapeshellarg($this->binary('mysql')),
                escapeshellarg($this->optionFileFor($source)),
                escapeshellarg($sql)
            );

        return $this->runShellCapture($command, 'server check', $timeout);
    }

    /** Full dump → (backup) → reset → import lifecycle for one database. */
    private function syncOne(AccessSettings $source, ?AccessSettings $target, bool $dumpOnly): void
    {
        $dumpFile = null;

        try {
            $dumpFile = $this->buildDumpPath($source->database);
            $this->dump($source, $dumpFile);

            if ($dumpOnly) {
                $this->info("Dump only — no database touched. File: {$dumpFile}");

                return;
            }

            if ($this->option('backup')) {
                $this->backupDestination($target);
            }

            $this->resetTarget($target);
            $this->importInto($target, $dumpFile);
            $this->info("Import complete into '{$target->database}'.");
        } finally {
            if ($dumpFile !== null && is_file($dumpFile)) {
                if ($dumpOnly || $this->option('keep-dump')) {
                    $this->line("Dump kept at: {$dumpFile}");
                } else {
                    @unlink($dumpFile);
                }
            }
        }
    }

    private function resolveSettings(string $connectionName): ?AccessSettings
    {
        $config = config("database.connections.{$connectionName}");
        if (! is_array($config) || ($config['driver'] ?? null) !== 'mysql') {
            $this->error("Connection '{$connectionName}' is not a configured MySQL connection.");

            return null;
        }

        return AccessSettings::fromConnection(
            $connectionName,
            $config,
            static fn (string $key, mixed $default = null): mixed => env($key, $default)
        );
    }

    private function resolveTarget(bool $pushRemote): ?AccessSettings
    {
        if (! $pushRemote) {
            // Mode 2 — the local default connection, always reached directly.
            $target = $this->resolveSettings((string) config('database.default'));
            $refusal = $target === null ? null : SyncGuard::localTargetRefusal($target, (array) config('mox3-utils.local_hosts', []));
            if ($refusal !== null) {
                $this->error($refusal);

                return null;
            }

            return $target;
        }

        // Mode 3 — a distinct remote target connection, strongly guarded.
        $targetConnection = (string) $this->option('target-connection');
        if ($targetConnection === '') {
            $this->error('--push-remote requires --target-connection=<name>.');

            return null;
        }

        if (! $this->option('force')) {
            $this->error('--push-remote is destructive on a remote server; re-run with --force to confirm.');

            return null;
        }

        $target = $this->resolveSettings($targetConnection);
        if ($target === null) {
            return null;
        }

        if ($target->isSsh()) {
            $this->error("--push-remote does not support an 'ssh'-access target ('{$targetConnection}'): a secure remote import cannot keep credentials off the command line over ssh-exec. Use 'tunnel' access to reach the target's database (or 'direct' if it is directly reachable).");

            return null;
        }

        $refusal = SyncGuard::pushTargetRefusal(
            $targetConnection,
            (array) config('mox3-utils.push_remote_targets', []),
            (array) config('mox3-utils.production_connections', [])
        );
        if ($refusal !== null) {
            $this->error($refusal);

            return null;
        }

        return $target;
    }

    private function openTunnelIfNeeded(AccessSettings $s, bool $checkPort = false): void
    {
        if (! $s->isTunnel()) {
            return;
        }

        $key = "{$s->sshTarget} {$s->tunnelRemote} {$s->tunnelLocalPort}";
        if ($checkPort || $this->option('push-remote')) {
            if (isset($this->tunnels[$key])) {
                return;
            }
            // Something else on the port would answer the checks for the wrong server.
            if ($conn = @fsockopen('127.0.0.1', (int) $s->tunnelLocalPort, $errno, $errstr, 1)) {
                fclose($conn);
                throw new RuntimeException("Local port {$s->tunnelLocalPort} is already in use; close what is using it so the tunnel can open.");
            }
        }

        $this->info("Opening SSH tunnel {$s->sshTarget} → {$s->tunnelRemote} (local :{$s->tunnelLocalPort})");
        $tunnel = new SshTunnel((string) $s->sshTarget, (string) $s->tunnelRemote, (int) $s->tunnelLocalPort);
        $tunnel->open($checkPort ? 10 : 15);
        $this->tunnels[$key] = $tunnel;
    }

    private function dump(AccessSettings $source, string $dumpFile): void
    {
        $this->info("Dumping {$source->database} → {$dumpFile}");

        $plan = $this->resolveTrimPlan($source);

        if ($plan !== null && ! $plan->isEmpty()) {
            $this->trimmedDump($source, $dumpFile, $plan);
        } else {
            $this->fullDump($source, $dumpFile);
        }

        if (! is_file($dumpFile) || filesize($dumpFile) === 0) {
            throw new RuntimeException('dump produced an empty file — aborting before touching the target.');
        }
    }

    /** Opt-in for a SELECT and SHOW VIEW source login: the option, else the config default. */
    private function readOnlySource(): bool
    {
        return (bool) $this->option('read-only-source') || (bool) config('mox3-utils.read_only_source', false);
    }

    /** The original single-pass full dump — unchanged behavior. */
    private function fullDump(AccessSettings $source, string $dumpFile): void
    {
        $options = ShellCommands::dumpOptions((bool) $this->option('data-only'), $this->readOnlySource());

        if ($source->isSsh()) {
            $command = ShellCommands::sshDumpCommand(
                (string) $source->sshTarget, $source->database, $options,
                $source->username, $source->password, $dumpFile, [ShellCommands::MARKER]
            );
        } else {
            $cnf = $this->optionFileFor($source);
            $command = ShellCommands::directDumpCommand(
                $this->binary('mysqldump'), $cnf, $options, $source->database, $dumpFile, [ShellCommands::MARKER]
            );
        }

        $this->runShell($command, 'dump');
    }

    /**
     * Two-pass dump: pass 1 dumps the whole DB minus the trimmed tables, pass 2
     * appends each trimmed table filtered to the retention window. A non-empty
     * guard runs between the passes so we never start appending onto a half dump.
     */
    private function trimmedDump(AccessSettings $source, string $dumpFile, TrimPlan $plan): void
    {
        $dataOnly = (bool) $this->option('data-only');
        $mainOptions = ShellCommands::dumpOptions($dataOnly, $this->readOnlySource());
        $appendOptions = ShellCommands::appendDumpOptions($dataOnly, $this->readOnlySource());
        $days = (int) $this->option('log-days');
        $ssh = $source->isSsh();
        $cnf = $ssh ? null : $this->optionFileFor($source);

        $ignore = [...$plan->tables(), ShellCommands::MARKER];

        // Pass 1 — full DB minus the trimmed tables.
        if ($ssh) {
            $main = ShellCommands::sshDumpCommand(
                (string) $source->sshTarget, $source->database, $mainOptions,
                $source->username, $source->password, $dumpFile, $ignore
            );
        } else {
            $main = ShellCommands::directDumpCommand(
                $this->binary('mysqldump'), $cnf, $mainOptions, $source->database, $dumpFile, $ignore
            );
        }
        $this->runShell($main, 'dump (main pass)');

        if (! is_file($dumpFile) || filesize($dumpFile) === 0) {
            throw new RuntimeException('main dump pass produced an empty file — aborting before appends.');
        }

        // Pass 2 — append each trimmed table with its WHERE filter.
        foreach ($plan->wheres as $table => $where) {
            if (strcasecmp((string) $table, ShellCommands::MARKER) === 0) {
                continue;
            }
            $this->line("  trimming {$table} (last {$days} days)");

            if ($ssh) {
                $append = ShellCommands::sshAppendCommand(
                    (string) $source->sshTarget, $source->database, $table, $appendOptions,
                    $source->username, $source->password, $where, $dumpFile
                );
            } else {
                $append = ShellCommands::appendDumpCommand(
                    $this->binary('mysqldump'), $cnf, $appendOptions, $source->database, $table, $where, $dumpFile
                );
            }
            $this->runShell($append, "dump {$table}");
        }
    }

    /**
     * Resolve the trim plan for this source, or null when trimming is off or no
     * rules apply (either falls back to a full dump). Prints any bare-name
     * missing-column warnings.
     */
    private function resolveTrimPlan(AccessSettings $source): ?TrimPlan
    {
        if (! $this->option('trim-logs')) {
            return null;
        }

        $spec = TrimSpec::fromConfigAndCli(
            (array) config('mox3-utils.trim_tables', []),
            (array) $this->option('trim-table')
        );

        if ($spec->isEmpty()) {
            $this->warn('--trim-logs is set but no trim tables are configured (mox3-utils.trim_tables / --trim-table) — dumping in full.');

            return null;
        }

        $plan = (new TrimPlanner($spec, $this->introspectorFor($source)))
            ->plan($source->database, (int) $this->option('log-days'));

        foreach ($plan->warnings as $warning) {
            $this->warn('  '.$warning);
        }

        return $plan;
    }

    /** PDO introspection for direct/tunnel, SSH-exec introspection for ssh. */
    private function introspectorFor(AccessSettings $source): SourceIntrospector
    {
        if ($source->isSsh()) {
            return new SshIntrospector(
                fn (StdinCommand $command): string => $this->runShellCapture($command, 'introspect'),
                (string) $source->sshTarget,
                $source->username,
                $source->password
            );
        }

        $pdo = $this->pdoFor($source);

        return new PdoIntrospector(function (string $sql, array $params) use ($pdo): array {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        });
    }

    private function pdoFor(AccessSettings $source): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;charset=%s',
            $source->effectiveHost(),
            $source->effectivePort(),
            ShellCommands::CHARSET
        );

        return new PDO($dsn, $source->username, $source->password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
        ]);
    }

    private function backupDestination(AccessSettings $target): void
    {
        $backup = $this->buildDumpPath($target->database.'_backup');
        $this->warn("Backing up destination {$target->database} → {$backup}");
        $cnf = $this->optionFileFor($target);
        $command = ShellCommands::directDumpCommand(
            $this->binary('mysqldump'), $cnf,
            $this->endpointOptions($target).' '.ShellCommands::dumpOptions(false), $target->database, $backup,
            [ShellCommands::MARKER] // restoring a backup must not mark a database
        );
        $this->runShell($command, 'backup');
    }

    private function resetTarget(AccessSettings $target): void
    {
        $sql = ShellCommands::resetDatabaseSql($target->database);
        if ($this->option('push-remote')) {
            // Again, because the dump may have taken hours.
            $state = $this->pushTargetState($target);
            if ($state !== 'empty' && $state !== 'marked') {
                throw new RuntimeException("target database '{$target->database}' is no longer confirmed as safe to erase.");
            }
            $sql = ShellCommands::pushResetSql($target->database, $state === 'empty');
        } elseif (($refusal = $this->tunnelRefusal($target)) !== null) {
            throw new RuntimeException($refusal); // one may have opened during the dump
        }

        $this->info("Resetting target database {$target->database}");
        $cnf = $this->optionFileFor($target);
        $command = sprintf(
            '%s --defaults-extra-file=%s %s -e %s',
            escapeshellarg($this->binary('mysql')),
            escapeshellarg($cnf),
            $this->endpointOptions($target).($this->option('push-remote') ? ' --skip-force' : ''),
            escapeshellarg($sql)
        );
        $this->runShell($command, 'reset target');
    }

    private function importInto(AccessSettings $target, string $dumpFile): void
    {
        $this->info("Importing into {$target->database}");
        $cnf = $this->optionFileFor($target);
        $command = ShellCommands::importCommand(
            $this->binary('mysql'),
            $cnf,
            $target->database,
            $dumpFile,
            (bool) $this->option('strip-foreign-keys'),
            // A push refuses to connect for the import unless the marker is there.
            $this->endpointOptions($target).($this->option('push-remote')
                ? ' --skip-force --init-command='.escapeshellarg(ShellCommands::markerProofSql($target->database))
                : '')
        );
        $this->runShell($command, 'import');
    }

    private function endpointOptions(AccessSettings $target): string
    {
        return implode(' ', array_map(
            'escapeshellarg',
            ShellCommands::endpointArgs($target->effectiveHost(), $target->effectivePort())
        ));
    }

    private function optionFileFor(AccessSettings $s): string
    {
        $cnf = MysqlOptionFile::write($s->effectiveHost(), $s->effectivePort(), $s->username, $s->password);
        $this->tempFiles[] = $cnf;

        return $cnf;
    }

    /** @param list<array{0:string, 1:string}> $pairs */
    private function printSummary(AccessSettings $source, ?AccessSettings $target, bool $dumpOnly, array $pairs): void
    {
        $dest = $dumpOnly || $target === null
            ? 'none (dump only — writes a file)'
            : $target->describe().'  (DROPPED + recreated)';

        $dbList = implode(', ', array_map(
            static fn (array $p): string => $p[0] === $p[1] ? $p[0] : "{$p[0]} → {$p[1]}",
            $pairs
        ));

        $this->table(['Setting', 'Value'], [
            ['Source', $source->describe()],
            ['Destination', $dest],
            ['Databases ('.count($pairs).')', $dbList],
            ['Data only', $this->option('data-only') ? 'yes' : 'no'],
            ['Strip foreign keys', $this->option('strip-foreign-keys') ? 'yes' : 'no'],
            ['Log tables', $this->option('trim-logs')
                ? 'trimmed to last '.(int) $this->option('log-days').' days'
                : 'full'],
        ]);
    }

    /** @param list<array{0:string, 1:string, 2:string}> $results */
    private function printResults(array $results, bool $dumpOnly): void
    {
        $this->line('');
        $this->table(
            ['Source DB', 'Target DB', 'Result'],
            array_map(
                static fn (array $r): array => [$r[0], $dumpOnly ? '—' : $r[1], $r[2]],
                $results
            )
        );
    }

    private function buildDumpPath(string $database): string
    {
        $dir = storage_path('app/exports');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        return $dir.'/'.$database.'_'.date('Y-m-d_His').'.sql.gz';
    }

    protected function binary(string $name): string
    {
        // MySQL 9+ clients dropped mysql_native_password, which many hosts
        // still use, so prefer an 8.x Homebrew client over whatever is on PATH.
        foreach (['8.4', '8.0'] as $version) {
            $brew = "/opt/homebrew/opt/mysql-client@{$version}/bin/{$name}";
            if (is_executable($brew)) {
                return $brew;
            }
        }

        return $name;
    }

    private function shellProcess(string|StdinCommand $command, ?float $timeout = null): Process
    {
        [$shell, $stdin] = $command instanceof StdinCommand ? [$command->command, $command->stdin] : [$command, null];
        // exec, so a timeout ends the (single) command and not only its shell.
        $process = new Process(['bash', '-c', 'set -o pipefail; '.($timeout === null ? '' : 'exec ').$shell], input: $stdin);
        $process->setTimeout($timeout);

        return $process;
    }

    private function runShell(string|StdinCommand $command, string $label): void
    {
        $process = $this->shellProcess($command);
        $process->run(function (string $type, string $buffer): void {
            $filtered = preg_replace('/.*Using a password on the command line.*\n?/', '', $buffer);
            if ($filtered !== '' && $filtered !== null) {
                $this->output->write($filtered);
            }
        });

        if (! $process->isSuccessful()) {
            throw new RuntimeException("{$label} failed (exit {$process->getExitCode()}).");
        }
    }

    /** Run a shell command and return its stdout (used for ssh introspection). */
    private function runShellCapture(string|StdinCommand $command, string $label, ?float $timeout = null): string
    {
        $process = $this->shellProcess($command, $timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("{$label} failed (exit {$process->getExitCode()}).");
        }

        return $process->getOutput();
    }

    /** Tear down shared infrastructure once at the end: temp option files + tunnels. */
    private function closeInfra(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];

        foreach ($this->tunnels as $tunnel) {
            $tunnel->close();
        }
        $this->tunnels = [];
    }
}
