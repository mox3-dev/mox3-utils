<?php

namespace Mox3\Utils\DbSync\Postgres;

/**
 * The only class that writes to a Postgres server. Call facts() first: it pins the server's system
 * identifier, which every later script checks in its own session.
 *
 * The copy is restored into a staging database with a random name. Until the swap the live database
 * is not touched; on any failure before that, call discard().
 */
final class LocalAdmin
{
    private const OURS = '^mox3sync_[0-9a-f]{12}_(new|old)$';

    /** psql's exit code for an SQL error under ON_ERROR_STOP. */
    private const SQL_ERROR = 3;

    /** Settings whose value is a list of quoted names; as one literal they would become a single name. */
    private const LIST_SETTINGS = [
        'search_path', 'local_preload_libraries', 'session_preload_libraries', 'shared_preload_libraries', 'temp_tablespaces', 'unix_socket_directories',
    ];

    private const SHOWN = 10;

    private const SWAP_TRIES = 5;

    private ?string $systemId = null;

    /** Set when a swap's outcome is unknown: drop nothing from then on. */
    private bool $frozen = false;

    /** @param  PgEndpoint  $admin  the target's host and port, a superuser login, the maintenance database */
    public function __construct(
        private readonly PgEndpoint $admin,
        private readonly PgBinaries $binaries,
        private readonly PgRunner $runner,
    ) {}

    /** @return array<string, mixed> PgCatalog::localFacts() plus 'system_id' (null when the login may not read it) */
    public function facts(string $database): array
    {
        $id = $this->psql(PgCatalog::systemId());
        if ($id->exitCode !== self::SQL_ERROR) {
            $systemId = (string) PgCatalog::decode(self::orFail($id)->stdout);
            if (preg_match('/^\d+$/D', $systemId) !== 1 || ($this->systemId ?? $systemId) !== $systemId) {
                throw new \RuntimeException('The local Postgres server is not the one seen before.');
            }
            $this->systemId = $systemId;
        }

        $facts = PgCatalog::decode(self::orFail($this->psql(PgCatalog::localFacts($database)))->stdout);

        return [...$facts, 'system_id' => $this->systemId];
    }

    /** Dump a local database to a file and check the dump. As a superuser, so row level security hides nothing. */
    public function backup(string $database, string $file, PgBinarySet $binaries): void
    {
        $this->script('', $database);

        try {
            $this->client(PgCommands::dumpArgs($binaries->pgDump(), false, $file), $database, readOnly: true);
            DumpFile::verify($this->runner, $binaries->pgRestore(), $file);
        } catch (\Throwable $e) {
            @unlink($file); // half a backup looks like a backup
            throw $e;
        }
    }

    /**
     * Create the empty staging database. If this throws, nothing is left behind.
     *
     * @param  array<string, mixed>  $source  SourceClient::facts()
     * @param  array<string, mixed>  $local  facts() for $live
     */
    public function stage(string $live, array $source, array $local): Staging
    {
        if (in_array($live, ['', 'postgres', 'template0', 'template1', $this->admin->database], true)
            || str_starts_with($live, 'mox3sync_') || strlen($live) > 63) {
            throw new \InvalidArgumentException("Refusing to replace database \"{$live}\".");
        }
        if ($this->systemId === null || ($local['system_id'] ?? null) !== $this->systemId) {
            throw new \RuntimeException('The local Postgres server has not been identified.');
        }
        if (! array_key_exists('database', $local) || ($local['database'] !== null && $local['database']['name'] !== $live)) {
            throw new \InvalidArgumentException("The local facts are not about database \"{$live}\".");
        }

        $existing = $local['database'];
        $liveOid = $existing === null ? null : (int) $existing['oid'];
        $wanted = $existing ?? $source['database'];
        $tag = 'mox3sync_'.bin2hex(random_bytes(6));
        [$name, $old] = ["{$tag}_new", "{$tag}_old"];

        // Before the try: the cleanup below goes by name, so the name must be free.
        $this->script($this->assertOid($live, $liveOid).$this->assertOid($name, null).$this->assertOid($old, null));

        try {
            $create = $this->createSql($name, $source['database']['encoding'], $wanted['owner'], $existing, (int) $local['major'])
                .'SELECT to_jsonb(oid::bigint) FROM pg_database WHERE datname = '.PgCatalog::literal($name).";\n";
            $oid = PgCatalog::decode($this->runner->shielded(fn (): PgResult => $this->script($create, app: $tag))->stdout);
            if (! is_int($oid)) {
                throw new \RuntimeException('Could not read the id of the staging database.');
            }

            $staging = new Staging($live, $liveOid, $name, $old, $oid, $this->systemId, $wanted);
            // Now rather than after the restore: it decides who can connect to the copy.
            $this->script($this->assertOid($name, $oid).self::aclSql($name, $wanted), app: $tag);
            if ($source['has_public'] === false) {
                $this->script($this->assertInside($staging)."DROP SCHEMA public;\n", $name, $tag);
            }

            return $staging;
        } catch (\Throwable $e) {
            $warning = $this->drop($name, isset($staging) ? $staging->oid : null, $live, $tag);
            if ($warning !== null) {
                throw new \RuntimeException($e->getMessage()."\n".$warning, 0, $e);
            }
            throw $e;
        }
    }

    /** Restore a dump into the staging database, then give it the database-level settings. */
    public function restore(Staging $staging, string $file, PgBinarySet $binaries): void
    {
        $this->script($this->assertInside($staging), $staging->name, $staging->tag());

        $this->client(PgCommands::restoreArgs($binaries->pgRestore(), $file, $staging->name), $staging->name, $staging->tag());

        // Only now: a statement_timeout or a read-only default would break the restore.
        $this->script($this->assertOid($staging->name, $staging->oid).self::settingsSql($staging), app: $staging->tag());
    }

    /**
     * Throws when the staging database differs from the source.
     *
     * @param  list<string>  $source  PgCatalog::inventory() of the source
     */
    public function checkInventory(Staging $staging, array $source, bool $ignoreMaintain): void
    {
        $sql = $this->assertInside($staging).PgCatalog::inventory($ignoreMaintain);
        $copy = PgCatalog::decode($this->script($sql, $staging->name, $staging->tag())->stdout);

        $differences = [
            ...array_map(static fn (string $line): string => "missing: {$line}", array_values(array_diff($source, $copy))),
            ...array_map(static fn (string $line): string => "not on the source: {$line}", array_values(array_diff($copy, $source))),
        ];
        if ($differences === []) {
            return;
        }

        $more = count($differences) - self::SHOWN;
        throw new \RuntimeException("The restored copy differs from the source (did the source change during the dump?):\n"
            .implode("\n", array_slice($differences, 0, self::SHOWN)).($more > 0 ? "\nand {$more} more" : ''));
    }

    /** Throws when the application's own login cannot use the staging database. */
    public function checkLogin(Staging $staging, PgEndpoint $app): void
    {
        if ($app->host !== $this->admin->host || $app->port !== $this->admin->port) {
            throw new \InvalidArgumentException('The application login is for another server.');
        }

        $result = $this->psql("SELECT to_jsonb(current_database()::text);\n", $app->withDatabase($staging->name), $staging->tag(), readOnly: true);
        if (! $result->ok() || PgCatalog::decode($result->stdout) !== $staging->name) {
            throw new \RuntimeException("The login [{$app->username}] cannot connect to the restored copy: ".trim($result->stderr));
        }
    }

    /**
     * Put the staging database in the place of the live one, which keeps its data under the old name. Both
     * renames happen in one transaction. If this throws anything but SwapUnknown, nothing has changed.
     *
     * @throws SwapUnknown
     */
    public function swap(Staging $staging): void
    {
        $this->runner->shielded(function () use ($staging): void {
            for ($try = 1; ; $try++) {
                $result = $error = null;
                try {
                    $result = $this->script($this->swapSql($staging), app: $staging->tag(), throw: false);
                } catch (\Throwable $e) {
                    $error = $e;
                }

                // The server's word, not psql's: a client can fail after the commit.
                if ($this->swapped($staging)) {
                    return;
                }
                if ($result === null) {
                    throw $error;
                }
                // 55006 is object_in_use.
                if (preg_match('/\b55006:/', $result->stderr) !== 1) {
                    // The first line; the rest is server source locations.
                    throw new \RuntimeException(rtrim('The swap failed and nothing was changed. '.strtok(trim($result->stderr), "\n")));
                }
                if ($try === self::SWAP_TRIES) {
                    throw new \RuntimeException("Other sessions keep using database \"{$staging->live}\", so nothing was changed. Stop them and sync again: ".$this->sessions($staging));
                }
                usleep(200000);
            }
        });
    }

    /**
     * After the swap, drop the database that was live before.
     *
     * @return ?string a warning naming what is left
     */
    public function dropOld(Staging $staging): ?string
    {
        if ($staging->liveOid === null) {
            return null;
        }

        return $this->drop($staging->old, $staging->liveOid, $staging->live, $staging->tag(), $this->assertOid($staging->live, $staging->oid));
    }

    /**
     * Drop the staging database. Never drops one that has become the live database. Does not throw, so
     * that it cannot hide the error that led here.
     *
     * @return ?string a warning naming what is left
     */
    public function discard(Staging $staging): ?string
    {
        return $this->drop($staging->name, $staging->oid, $staging->live, $staging->tag());
    }

    /**
     * The one place that drops a database.
     *
     * @param  ?int  $oid  null when unknown, because CREATE DATABASE did not report back
     * @param  string  $guard  more SQL that must succeed first
     * @return ?string a warning naming what is left
     */
    private function drop(string $name, ?int $oid, string $live, string $tag, string $guard = ''): ?string
    {
        if (preg_match('/'.self::OURS.'/D', $name) !== 1 || $name === $live) {
            throw new \LogicException("Refusing to drop database \"{$name}\".");
        }
        if ($this->frozen) {
            return "Database {$name} was kept, because it could not be determined which database is live.";
        }

        $text = PgCatalog::literal($name);
        $pattern = PgCatalog::literal(self::OURS);
        $otherOid = $oid === null ? 'false' : "d.oid <> {$oid}::oid";
        $guard .= self::do(<<<SQL
            BEGIN
                IF {$text} !~ {$pattern} OR {$text} = {$this->text($live)} OR EXISTS (
                    SELECT 1 FROM pg_database d WHERE d.datname = {$text} AND {$otherOid}
                ) THEN
                    RAISE EXCEPTION 'refusing to drop it: it is not the database this sync made';
                END IF;
            END
            SQL);
        if ($oid !== null) {
            $guard .= $this->assertNotLive($live, $oid);
        }

        try {
            $this->runner->shielded(function () use ($guard, $name, $tag): void {
                $this->settle($tag);
                $this->script($guard.'DROP DATABASE IF EXISTS '.PgCatalog::ident($name)." WITH (FORCE);\n");
            });

            return null;
        } catch (\Throwable $e) {
            return "Database {$name} may be left on the local server: ".trim($e->getMessage());
        }
    }

    /**
     * End server sessions that outlived their client, so that what they were doing is decided. A killed
     * psql does not stop the statement it sent.
     */
    private function settle(string $tag): void
    {
        $sql = 'SELECT to_jsonb(count(pg_terminate_backend(pid))) FROM pg_stat_activity WHERE application_name = '.PgCatalog::literal($tag)." AND pid <> pg_backend_pid();\n";

        for ($try = 0; $try < 40; $try++) {
            if (PgCatalog::decode($this->script($sql)->stdout) === 0) {
                return;
            }
            usleep(250000);
        }

        throw new \RuntimeException('An earlier session of this sync does not end.');
    }

    private function swapSql(Staging $staging): string
    {
        $live = $this->text($staging->live);
        $name = $this->text($staging->name);
        $old = $this->text($staging->old);
        $liveOid = $staging->liveOid === null ? 'NULL::oid' : "{$staging->liveOid}::oid";
        $moveLive = $staging->liveOid === null ? '' : "EXECUTE format('ALTER DATABASE %I RENAME TO %I', {$live}, {$old});";

        // One statement, so one transaction. The sessions are ended right before the rename and not waited
        // for: the rename itself waits, with a lock that keeps new ones out.
        return "\\set VERBOSITY verbose\n"
            .$this->assertOid($staging->live, $staging->liveOid)
            .$this->assertOid($staging->name, $staging->oid)
            .self::do(<<<SQL
                BEGIN
                    PERFORM pg_terminate_backend(pid) FROM pg_stat_activity
                    WHERE datid IN ({$liveOid}, {$staging->oid}::oid) AND pid <> pg_backend_pid();
                    {$moveLive}
                    EXECUTE format('ALTER DATABASE %I RENAME TO %I', {$name}, {$live});

                    -- By id: the names could have changed hands since the check above.
                    IF (SELECT oid FROM pg_database WHERE datname = {$live}) IS DISTINCT FROM {$staging->oid}::oid
                        OR (SELECT oid FROM pg_database WHERE datname = {$old}) IS DISTINCT FROM {$liveOid} THEN
                        RAISE EXCEPTION 'the databases changed during the swap';
                    END IF;
                END
                SQL);
    }

    /** Whether the staging database has the live name. */
    private function swapped(Staging $staging): bool
    {
        $name = static fn (?int $oid): string => $oid === null ? 'NULL' : "(SELECT datname::text FROM pg_database WHERE oid = {$oid}::oid)";
        $sql = "SELECT jsonb_build_object('copy', {$name($staging->oid)}, 'live', {$name($staging->liveOid)});\n";

        for ($try = 1; ; $try++) {
            try {
                $this->settle($staging->tag());
                $now = PgCatalog::decode($this->script($sql)->stdout);
                break;
            } catch (\Throwable $e) {
                if ($try === self::SWAP_TRIES) {
                    throw $this->swapUnknown($staging, $e);
                }
                sleep(1);
            }
        }

        if ($now['copy'] === $staging->live) {
            return true;
        }
        // Not swapped if the copy is where it was, or someone removed it and the live database is where it was.
        if ($now['copy'] === $staging->name || ($now['copy'] === null && $now['live'] === $staging->live)) {
            return false;
        }

        throw $this->swapUnknown($staging);
    }

    private function swapUnknown(Staging $staging, ?\Throwable $cause = null): SwapUnknown
    {
        $this->frozen = true;

        return new SwapUnknown("The swap may or may not have happened, so nothing was dropped. Check the databases \"{$staging->live}\", {$staging->name} and {$staging->old} on the local server by hand."
            .($cause === null ? '' : ' '.trim($cause->getMessage())), 0, $cause);
    }

    /** The sessions that block a swap, for a message. */
    private function sessions(Staging $staging): string
    {
        $oids = $staging->oid.($staging->liveOid === null ? '' : ", {$staging->liveOid}");
        $sql = "SELECT coalesce(jsonb_agg(format('pid %s (%s, %s)', pid, usename, application_name) ORDER BY pid), '[]'::jsonb) FROM pg_stat_activity WHERE datid IN ({$oids});\n";

        try {
            $list = PgCatalog::decode($this->script($sql)->stdout);
        } catch (\Throwable) {
            $list = [];
        }

        return $list === [] ? 'none is open right now' : implode(', ', $list);
    }

    /** @param  ?array<string, mixed>  $existing  the local database to take the locale from */
    private function createSql(string $name, string $encoding, string $owner, ?array $existing, int $major): string
    {
        $sql = 'CREATE DATABASE '.PgCatalog::ident($name).' TEMPLATE template0 OWNER '.PgCatalog::ident($owner).' ENCODING '.self::constant($encoding);

        if ($existing !== null) {
            $sql .= ' LC_COLLATE '.self::constant($existing['collate']).' LC_CTYPE '.self::constant($existing['ctype']);
            if ($major >= 15) {
                [$provider, $option] = match ($existing['locale_provider']) {
                    'c' => ['libc', null],
                    'i' => ['icu', 'ICU_LOCALE'],
                    'b' => ['builtin', 'BUILTIN_LOCALE'],
                    default => throw new \RuntimeException("Unknown locale provider [{$existing['locale_provider']}]."),
                };
                $sql .= " LOCALE_PROVIDER {$provider}";
                if ($option !== null) {
                    $sql .= " {$option} ".self::constant((string) $existing['locale']);
                }
                if (($existing['icu_rules'] ?? null) !== null) {
                    $sql .= ' ICU_RULES '.self::constant($existing['icu_rules']);
                }
            }
        }

        return $sql.";\n";
    }

    /**
     * The same rights as on the model database. All are granted by the owner, whoever granted them there.
     *
     * @param  array<string, mixed>  $wanted
     */
    private static function aclSql(string $name, array $wanted): string
    {
        if ($wanted['acl'] === null) {
            return '';
        }

        $database = PgCatalog::ident($name);
        $sql = "BEGIN;\nREVOKE ALL ON DATABASE {$database} FROM PUBLIC, ".PgCatalog::ident($wanted['owner']).";\n";
        foreach ($wanted['acl'] as $grant) {
            if (! in_array($grant['privilege'], ['CREATE', 'CONNECT', 'TEMPORARY'], true)) {
                throw new \RuntimeException("Unknown database privilege [{$grant['privilege']}].");
            }
            $grantee = $grant['grantee'] === null ? 'PUBLIC' : PgCatalog::ident($grant['grantee']);
            $sql .= "GRANT {$grant['privilege']} ON DATABASE {$database} TO {$grantee}".($grant['grantable'] ? ' WITH GRANT OPTION' : '').";\n";
        }

        return $sql."COMMIT;\n";
    }

    private static function settingsSql(Staging $staging): string
    {
        $database = PgCatalog::ident($staging->name);
        // Below -1 is Postgres's mark for a broken database, not a limit.
        $sql = "ALTER DATABASE {$database} CONNECTION LIMIT ".max(-1, (int) $staging->database['connection_limit']).";\n";

        foreach ($staging->database['settings'] as $entry) {
            $alter = $entry['role'] === null ? "ALTER DATABASE {$database}" : 'ALTER ROLE '.PgCatalog::ident($entry['role'])." IN DATABASE {$database}";
            foreach ($entry['config'] as $setting) {
                [$key, $value] = explode('=', $setting, 2);
                $quoted = implode('.', array_map(PgCatalog::ident(...), explode('.', $key)));
                if (in_array(strtolower($key), self::LIST_SETTINGS, true)) {
                    $sql .= 'BEGIN; DO '.self::quoteBody('BEGIN PERFORM pg_catalog.set_config('.PgCatalog::literal($key).', '.PgCatalog::literal($value).', true); END')
                        ."; {$alter} SET {$quoted} FROM CURRENT; COMMIT;\n";
                } else {
                    $sql .= "{$alter} SET {$quoted} = ".self::constant($value).";\n";
                }
            }
        }

        return $sql;
    }

    /** SQL that fails unless the database with this name has this id (null: there is none). */
    private function assertOid(string $name, ?int $oid): string
    {
        $expected = $oid === null ? 'NULL' : "{$oid}::oid";

        return self::do(<<<SQL
            BEGIN
                IF (SELECT oid FROM pg_database WHERE datname = {$this->text($name)}) IS DISTINCT FROM {$expected} THEN
                    RAISE EXCEPTION '%', 'database ' || quote_ident({$this->text($name)}) || ' was created, dropped or replaced during the sync';
                END IF;
            END
            SQL);
    }

    private function assertNotLive(string $live, int $oid): string
    {
        return self::do(<<<SQL
            BEGIN
                IF EXISTS (SELECT 1 FROM pg_database WHERE datname = {$this->text($live)} AND oid = {$oid}::oid) THEN
                    RAISE EXCEPTION 'refusing to drop it: it is the live database';
                END IF;
            END
            SQL);
    }

    /** SQL that fails unless the session is in the staging database. */
    private function assertInside(Staging $staging): string
    {
        return self::do(<<<SQL
            BEGIN
                IF current_database()::text <> {$this->text($staging->name)} THEN
                    RAISE EXCEPTION 'not connected to the staging database';
                END IF;
            END
            SQL).$this->assertOid($staging->name, $staging->oid);
    }

    /** Run SQL after checking, in the same session, that this is the pinned server and a superuser. */
    private function script(string $sql, ?string $database = null, ?string $app = null, bool $throw = true): PgResult
    {
        if ($this->systemId === null) {
            throw new \LogicException('The local Postgres server has not been identified.');
        }

        // The settings of the login or the database must not get in the way. The plain SET comes first
        // because a very short timeout would stop the block itself.
        $prologue = "SET statement_timeout = 0;\n".self::do(<<<SQL
            BEGIN
                IF (SELECT system_identifier::text FROM pg_control_system()) IS DISTINCT FROM '{$this->systemId}' THEN
                    RAISE EXCEPTION 'this is not the Postgres server seen at the start of the sync';
                END IF;
                IF NOT coalesce((SELECT rolsuper FROM pg_roles WHERE rolname = current_user), false) THEN
                    RAISE EXCEPTION 'the local admin login is not a superuser';
                END IF;
                PERFORM set_config(name, '0', false) FROM pg_settings
                WHERE name IN ('lock_timeout', 'idle_in_transaction_session_timeout', 'transaction_timeout');
                PERFORM set_config('default_transaction_read_only', 'off', false);
            END
            SQL);

        $result = $this->psql($prologue.$sql, $this->admin->withDatabase($database ?? $this->admin->database), $app);

        return $throw ? self::orFail($result) : $result;
    }

    private function psql(string $sql, ?PgEndpoint $endpoint = null, ?string $app = null, bool $readOnly = false): PgResult
    {
        $endpoint ??= $this->admin;

        return $this->connected($endpoint, $app, $readOnly, fn (array $env): PgResult => $this->runner->run(
            PgCommands::psqlArgs($this->binaries->any('psql')), $env, PgCommands::sql($sql), throw: false,
        ));
    }

    /** @param  list<string>  $argv  pg_dump or pg_restore */
    private function client(array $argv, string $database, ?string $app = null, bool $readOnly = false): void
    {
        $this->connected($this->admin->withDatabase($database), $app, $readOnly, fn (array $env): PgResult => $this->runner->run($argv, $env));
    }

    /** @param  callable(array<string, string>): PgResult  $run */
    private function connected(PgEndpoint $endpoint, ?string $app, bool $readOnly, callable $run): PgResult
    {
        $passFile = PgPassFile::create($endpoint->password);

        try {
            return $run(($app === null ? [] : ['PGAPPNAME' => $app]) + PgCommands::env($endpoint, $passFile->path(), $readOnly));
        } finally {
            $passFile->remove();
        }
    }

    private static function orFail(PgResult $result): PgResult
    {
        if (! $result->ok()) {
            throw new \RuntimeException(trim($result->stderr) !== '' ? trim($result->stderr) : "psql exited with code {$result->exitCode}.");
        }

        return $result;
    }

    private function text(string $value): string
    {
        return PgCatalog::literal($value);
    }

    /** A string constant for places that take no expression, such as SET and CREATE DATABASE. */
    private static function constant(string $value): string
    {
        return substr(PgCatalog::literal($value), 0, -strlen('::text'));
    }

    private static function do(string $body): string
    {
        return 'DO '.self::quoteBody($body).";\n";
    }

    /** Dollar quotes with a random tag, since the body can hold a database name. */
    private static function quoteBody(string $body): string
    {
        $tag = '$mox3_'.bin2hex(random_bytes(6)).'$';

        return "{$tag}\n{$body}\n{$tag}";
    }
}
