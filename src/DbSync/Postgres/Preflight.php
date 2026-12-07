<?php

namespace Mox3\Utils\DbSync\Postgres;

use Mox3\Utils\DbSync\AccessSettings;

/**
 * Decides from the collected facts whether a sync may start. Pure: connects to nothing. A fact that is
 * missing or of the wrong type is a problem, never a pass.
 *
 * Source facts: SourceClient::facts(). Local facts: PgCatalog::localFacts() plus 'system_id'.
 * Clients: major versions, null when not found: 'pg_dump', 'pg_restore' and 'psql' on this machine,
 * 'remote_pg_dump' on the ssh host (ssh access only).
 */
final class Preflight
{
    private const OLDEST = 14;

    private const SHOWN = 20;

    private const ATTRIBUTES = [
        'login' => 'LOGIN',
        'superuser' => 'SUPERUSER',
        'bypassrls' => 'BYPASSRLS',
        'createrole' => 'CREATEROLE',
        'createdb' => 'CREATEDB',
        'inherit' => 'INHERIT',
    ];

    /** @var list<string> */
    private array $problems = [];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $local
     * @param  array<string, ?int>  $clients
     */
    private function __construct(
        private readonly array $source,
        private readonly array $local,
        private readonly array $clients,
        private readonly AccessSettings $access,
    ) {}

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $local
     * @param  array<string, ?int>  $clients
     * @param  list<string>  $localHosts
     */
    public static function import(array $source, array $local, array $clients, AccessSettings $access, array $localHosts): PreflightResult
    {
        $check = new self($source, $local, $clients, $access);
        $check->importVersions();
        $check->source();
        $check->localServer($localHosts);
        $check->roles();
        $check->extensions();
        $check->copyWarnings();

        return $check->result();
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, ?int>  $clients
     */
    public static function dumpOnly(array $source, array $clients, AccessSettings $access): PreflightResult
    {
        $check = new self($source, [], $clients, $access);
        $check->dumpOnlyVersions();
        $check->source();

        return $check->result();
    }

    private function result(): PreflightResult
    {
        return new PreflightResult(array_values(array_unique($this->problems)), array_values(array_unique($this->warnings)));
    }

    private function importVersions(): void
    {
        $source = $this->major('source');
        $local = $this->major('local');

        if ($source !== null && $local !== null && $source > $local) {
            $this->problems[] = "The source runs Postgres {$source} and the local server runs {$local}. Upgrade the local server to {$source} or newer.";
        }
        if ($local === null) {
            return;
        }

        foreach (['psql', 'pg_dump', 'pg_restore'] as $name) {
            $client = $this->client($name);
            if ($client !== $local) {
                $found = $client === null ? 'none was found' : "found {$client}";
                $this->problems[] = "The local server runs Postgres {$local}, so the local {$name} must be version {$local} too ({$found}). Install the Postgres {$local} clients or set mox3-utils.postgres.bin_dir.";
            }
        }

        if ($this->access->isSsh() && $source !== null) {
            $remote = $this->client('remote_pg_dump');
            if ($remote === null || $remote < $source || $remote > $local) {
                $found = $remote === null ? 'its version could not be read' : "found {$remote}";
                $this->problems[] = "pg_dump on the ssh host must be version {$source} (the source server) to {$local} (the local server); {$found}.";
            }
        }
    }

    private function dumpOnlyVersions(): void
    {
        $source = $this->major('source');
        if ($source === null) {
            return;
        }

        $ssh = $this->access->isSsh();
        $where = $ssh ? 'on the ssh host' : 'on this machine';
        $dump = $this->client($ssh ? 'remote_pg_dump' : 'pg_dump');
        $restore = $this->client('pg_restore');

        if ($dump === null) {
            $this->problems[] = "No usable pg_dump {$where}; the source runs Postgres {$source}, so it must be version {$source} or newer.";
        } elseif ($dump < $source) {
            $this->problems[] = "pg_dump {$where} is version {$dump} and the source runs Postgres {$source}; it must be version {$source} or newer.";
        }

        $needed = max($source, $dump ?? 0);
        if ($restore === null || $restore < $needed) {
            $found = $restore === null ? 'none was found' : "found {$restore}";
            $this->problems[] = "pg_restore on this machine must be version {$needed} or newer to check the dump ({$found}).";
        }
    }

    /** What both variants require of the source. */
    private function source(): void
    {
        if ($this->fact('source', 'read_only', 'is_bool') === false) {
            $this->problems[] = 'The source did not accept a read-only session, which usually means a connection pooler. Use the direct host of the source database, not a pooler.';
        }

        $user = $this->fact('source', 'user', 'is_string');
        $login = is_string($user) && $user !== '' ? $user : null;
        $this->unreadable($login);

        $tables = $this->names('source', 'rls_tables');
        if ($tables !== null && $tables !== []) {
            $sql = $login === null ? '' : "\nAs a superuser on the source: ALTER ROLE ".PgCatalog::ident($login).' BYPASSRLS;';
            $this->problems[] = 'Row level security hides rows of these source tables from the production login, so pg_dump cannot copy them: '
                .self::show($tables).'. Use a login with BYPASSRLS (recommended: pg_read_all_data plus BYPASSRLS), a superuser, or the owner of the tables (ownership is not enough where FORCE ROW LEVEL SECURITY is set).'.$sql;
        }
    }

    private function unreadable(?string $login): void
    {
        $facts = $this->fact('source', 'unreadable', 'is_array');
        if ($facts === null) {
            return;
        }

        $found = [];
        foreach (['schemas', 'tables', 'sequences'] as $kind) {
            $names = self::nameList($facts[$kind] ?? null);
            if ($names === null) {
                $this->unknown('source', "unreadable.{$kind}");
            } elseif ($names !== []) {
                $found[] = "{$kind}: ".self::show($names);
            }
        }
        if ($found !== []) {
            $sql = $login === null ? '' : "\nAs a superuser on the source: GRANT pg_read_all_data TO ".PgCatalog::ident($login).';';
            $this->problems[] = "The production login cannot read everything pg_dump needs.\n".implode("\n", $found).$sql;
        }

        $objects = $facts['large_objects'] ?? null;
        if (! is_int($objects)) {
            $this->unknown('source', 'unreadable.large_objects');
        } elseif ($objects > 0) {
            $this->problems[] = "The production login cannot read {$objects} large object(s) in the source. Grant it SELECT on each (pg_read_all_data does not cover large objects) or use their owner.";
        }
    }

    /** @param  list<string>  $localHosts */
    private function localServer(array $localHosts): void
    {
        if ($this->fact('local', 'superuser', 'is_bool') === false) {
            $user = $this->local['user'] ?? null;
            $this->problems[] = 'The local admin login'.(is_string($user) ? " [{$user}]" : '').' is not a superuser. Set mox3-utils.postgres.admin_username and admin_password to a local superuser.';
        }

        $addr = $this->local['server_addr'] ?? null;
        if (! array_key_exists('server_addr', $this->local) || ! ($addr === null || is_string($addr))) {
            $this->unknown('local', 'server_addr');
            $addr = null;
        }
        $id = static fn (mixed $value): ?string => is_string($value) ? $value : null;
        array_push($this->problems, ...LocalGuard::serverProblems(
            $localHosts, $addr, $id($this->source['system_id'] ?? null), $id($this->local['system_id'] ?? null),
        ));

        foreach ([
            'prepared_transactions' => 'has prepared transactions, which block replacing it. Commit or roll back',
            'logical_slots' => 'has logical replication slots, which block replacing it. Drop',
            'subscriptions' => 'has subscriptions, which block replacing it. Drop',
        ] as $key => $text) {
            $names = $this->names('local', $key);
            if ($names !== null && $names !== []) {
                $this->problems[] = "The local database {$text}: ".self::show($names).'.';
            }
        }

        // The database settings are carried over from here, or from the source on a first run.
        $source = $this->fact('source', 'database', 'is_array');
        if ($source !== null && (! is_string($source['encoding'] ?? null) || $source['encoding'] === '')) {
            $this->unknown('source', 'database.encoding');
        }
        $this->fact('source', 'has_public', 'is_bool');
        if ($this->fact('source', 'inventory', 'is_array') === []) {
            $this->unknown('source', 'inventory');
        }
        $this->fact('local', 'connections', 'is_array');

        if ($this->localExists() === null) {
            $this->unknown('local', 'database');
        }

        $leftovers = $this->names('local', 'leftovers');
        if ($leftovers !== null && $leftovers !== []) {
            $this->warnings[] = 'Databases left by an earlier sync: '.self::show($leftovers).'. Drop them by hand once you know they are not needed.';
        }
    }

    private function roles(): void
    {
        $required = $this->names('source', 'required_roles');
        $databaseRoles = $this->names('source', 'database_roles');
        $sourceRoles = $this->fact('source', 'roles', 'is_array');
        $localRoles = $this->fact('local', 'roles', 'is_array');
        $sourcePairs = $this->pairs('source');
        $localPairs = $this->pairs('local');
        $exists = $this->localExists();

        if ($required === null || $databaseRoles === null || $sourceRoles === null || $localRoles === null
            || $sourcePairs === null || $localPairs === null || $exists === null) {
            return; // already a problem
        }

        // Without a local database, its owner, grants and settings come from the source too.
        if (! $exists) {
            $required = array_values(array_unique([...$required, ...$databaseRoles]));
        }

        $missing = [];
        foreach ($required as $role) {
            $here = array_key_exists($role, $localRoles);
            foreach (['source' => $sourceRoles[$role] ?? null] + ($here ? ['local' => $localRoles[$role]] : []) as $side => $attributes) {
                if (! self::attributesKnown($attributes)) {
                    $this->unknown($side, "roles.{$role}");

                    continue 2;
                }
            }
            if ($here) {
                $this->compareRole($role, $sourceRoles[$role], $localRoles[$role]);
            } else {
                $missing[] = $role;
            }
        }

        $known = [...$required, ...array_map('strval', array_keys($localRoles))];
        $grants = [];
        foreach ($sourcePairs as $pair) {
            [$role, $member] = $pair;
            $relevant = in_array($member, $required, true) || (in_array($role, $required, true) && in_array($member, $known, true));
            if (! $relevant || in_array($pair, $localPairs, true)) {
                continue;
            }
            $touchesMissing = in_array($role, $missing, true) || in_array($member, $missing, true);
            if ($touchesMissing && in_array($role, $known, true)) {
                $grants[] = $pair;
            } else {
                $this->warnings[] = "On the source, role [{$member}] is a member of [{$role}]; locally it is not.";
            }
        }
        foreach ($localPairs as $pair) {
            [$role, $member] = $pair;
            if (in_array($member, $required, true) && ! in_array($pair, $sourcePairs, true)) {
                $this->warnings[] = "Locally, role [{$member}] is a member of [{$role}]; on the source it is not.";
            }
        }

        if ($missing !== []) {
            $this->problems[] = self::missingRoles($missing, $sourceRoles, $grants);
        }
    }

    /**
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $local
     */
    private function compareRole(string $role, array $source, array $local): void
    {
        $differences = [];
        foreach (self::ATTRIBUTES as $key => $word) {
            if ($source[$key] !== $local[$key]) {
                $differences[] = ($source[$key] ? $word : "NO{$word}").' on the source and '.($local[$key] ? $word : "NO{$word}").' locally';
            }
        }
        if ($source['search_path'] !== $local['search_path']) {
            $path = static fn (?string $value): string => $value === null ? 'not set' : "[{$value}]";
            $differences[] = 'search_path is '.$path($source['search_path']).' on the source and '.$path($local['search_path']).' locally';
        }
        if ($differences !== []) {
            $this->warnings[] = "Role [{$role}] differs: ".implode('; ', $differences).'.';
        }
    }

    /**
     * @param  list<string>  $missing
     * @param  array<string, array<string, mixed>>  $roles
     * @param  list<array{0: string, 1: string}>  $grants
     */
    private static function missingRoles(array $missing, array $roles, array $grants): string
    {
        $sql = [];
        foreach ($missing as $role) {
            $words = [];
            foreach (self::ATTRIBUTES as $key => $word) {
                // Say LOGIN and INHERIT either way; of the rest, only what is on.
                if ($roles[$role][$key] || in_array($key, ['login', 'inherit'], true)) {
                    $words[] = $roles[$role][$key] ? $word : "NO{$word}";
                }
            }
            $name = PgCatalog::ident($role);
            $sql[] = "CREATE ROLE {$name} ".implode(' ', $words).';';
            if ($roles[$role]['search_path'] !== null) {
                // search_path is a list, so it cannot be set from one quoted literal.
                $path = PgCatalog::literal($roles[$role]['search_path']);
                $sql[] = "BEGIN; SELECT set_config('search_path', {$path}, true); ALTER ROLE {$name} SET search_path FROM CURRENT; COMMIT;";
            }
        }
        foreach ($grants as [$role, $member]) {
            $sql[] = 'GRANT '.PgCatalog::ident($role).' TO '.PgCatalog::ident($member).';';
        }

        return 'The local server lacks roles the source database uses: '.implode(', ', $missing)
            .". Run this as a local superuser, set passwords for the roles that log in, then sync again:\n".implode("\n", $sql);
    }

    private function extensions(): void
    {
        $needed = $this->names('source', 'extensions');
        $available = $this->names('local', 'available_extensions');
        if ($needed === null || $available === null) {
            return;
        }

        $missing = array_values(array_diff($needed, $available));
        if ($missing !== []) {
            $this->problems[] = 'The local server lacks extensions the source database uses: '.self::show($missing).'. Install them first.';
        }
    }

    private function copyWarnings(): void
    {
        $servers = $this->names('source', 'foreign_servers');
        if ($servers !== null && $servers !== []) {
            $this->warnings[] = 'The source has foreign servers: '.self::show($servers).'. The local copy could reach what they point to, production included.';
        }
        if ($this->fact('source', 'pg_cron', 'is_bool') === true) {
            $this->warnings[] = 'The source uses pg_cron. The local copy could run its scheduled jobs.';
        }
    }

    private function major(string $side): ?int
    {
        $major = $this->fact($side, 'major', 'is_int');
        if ($major !== null && $major < self::OLDEST) {
            $this->problems[] = "The {$side} server runs Postgres {$major}; the sync needs ".self::OLDEST.' or newer.';
        }

        return $major;
    }

    private function client(string $name): ?int
    {
        $major = $this->clients[$name] ?? null;

        return is_int($major) ? $major : null;
    }

    /** Null when not known. PgCatalog::localFacts() says null for a database that does not exist. */
    private function localExists(): ?bool
    {
        if (! array_key_exists('database', $this->local)) {
            return null;
        }
        if ($this->local['database'] === null) {
            return false;
        }

        return is_array($this->local['database']) && is_int($this->local['database']['oid'] ?? null) ? true : null;
    }

    /** @param  callable(mixed): bool  $is */
    private function fact(string $side, string $key, callable $is): mixed
    {
        $value = ($side === 'source' ? $this->source : $this->local)[$key] ?? null;
        if ($is($value)) {
            return $value;
        }
        $this->unknown($side, $key);

        return null;
    }

    /** @return ?list<string> */
    private function names(string $side, string $key): ?array
    {
        $names = self::nameList(($side === 'source' ? $this->source : $this->local)[$key] ?? null);
        if ($names === null) {
            $this->unknown($side, $key);
        }

        return $names;
    }

    /** @return ?list<array{0: string, 1: string}> [role, member] */
    private function pairs(string $side): ?array
    {
        $pairs = $this->fact($side, 'memberships', 'is_array');
        foreach ($pairs ?? [] as $pair) {
            if (count(self::nameList($pair) ?? []) !== 2) {
                $this->unknown($side, 'memberships');

                return null;
            }
        }

        return $pairs;
    }

    private function unknown(string $side, string $key): void
    {
        $this->problems[] = "Could not read [{$key}] from the {$side} server, so the sync cannot tell whether it is safe.";
    }

    /** @return ?list<string> */
    private static function nameList(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || array_filter($value, 'is_string') !== $value) {
            return null;
        }

        return $value;
    }

    private static function attributesKnown(mixed $attributes): bool
    {
        if (! is_array($attributes) || ! array_key_exists('search_path', $attributes)
            || ! ($attributes['search_path'] === null || is_string($attributes['search_path']))) {
            return false;
        }
        foreach (array_keys(self::ATTRIBUTES) as $key) {
            if (! is_bool($attributes[$key] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /** @param  list<string>  $names */
    private static function show(array $names): string
    {
        $more = count($names) - self::SHOWN;

        return implode(', ', array_slice($names, 0, self::SHOWN)).($more > 0 ? " and {$more} more" : '');
    }
}
