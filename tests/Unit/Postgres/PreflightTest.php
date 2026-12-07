<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\Postgres\Preflight;
use Mox3\Utils\DbSync\Postgres\PreflightResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PreflightTest extends TestCase
{
    private const ROLE = [
        'login' => true, 'superuser' => false, 'bypassrls' => false, 'createrole' => false,
        'createdb' => false, 'inherit' => true, 'search_path' => null,
    ];

    public function test_a_good_setup_passes(): void
    {
        foreach (['direct', 'tunnel', 'ssh'] as $access) {
            foreach ([$this->import(access: $access), $this->dumpOnly(access: $access)] as $result) {
                $this->assertSame([], $result->problems);
                $this->assertSame([], $result->warnings);
                $this->assertTrue($result->ok());
            }
        }
    }

    public function test_ssh_source_on_loopback_with_the_same_endpoint_as_the_target_passes(): void
    {
        // Same host, port and name as the target; only the system identifier tells them apart.
        $this->assertTrue($this->import(access: 'ssh')->ok());
        $this->assertProblem('same cluster', $this->import(['system_id' => '222'], access: 'ssh'));
    }

    public function test_postgres_13_is_refused_on_either_side(): void
    {
        $this->assertProblem('source server runs Postgres 13', $this->import(['major' => 13]));
        $this->assertProblem('source server runs Postgres 13', $this->dumpOnly(['major' => 13]));
        $this->assertProblem('local server runs Postgres 13', $this->import(['major' => 13], ['major' => 13], ['psql' => 13, 'pg_dump' => 13, 'pg_restore' => 13]));
    }

    public function test_a_source_newer_than_the_local_server_is_refused(): void
    {
        $this->assertProblem('The source runs Postgres 18 and the local server runs 17', $this->import(['major' => 18], ['major' => 17], ['psql' => 17, 'pg_dump' => 17, 'pg_restore' => 17]));
        $this->assertTrue($this->import(['major' => 14])->ok());
    }

    #[DataProvider('clientNames')]
    public function test_local_clients_must_match_the_local_server(string $name): void
    {
        $this->assertProblem("local {$name} must be version 18 too (found 19)", $this->import(clients: [$name => 19]));
        $this->assertProblem("local {$name} must be version 18 too (found 17)", $this->import(clients: [$name => 17]));
        $this->assertProblem("local {$name} must be version 18 too (none was found)", $this->import(clients: [$name => null]));
    }

    public static function clientNames(): array
    {
        return [['psql'], ['pg_dump'], ['pg_restore']];
    }

    public function test_remote_pg_dump_must_be_between_source_and_local(): void
    {
        foreach ([16, 17, 18] as $major) {
            $this->assertTrue($this->import(['major' => 16], clients: ['remote_pg_dump' => $major], access: 'ssh')->ok());
        }
        $this->assertProblem('version 16 (the source server) to 18 (the local server); found 15', $this->import(['major' => 16], clients: ['remote_pg_dump' => 15], access: 'ssh'));
        $this->assertProblem('found 19', $this->import(['major' => 16], clients: ['remote_pg_dump' => 19], access: 'ssh'));
        $this->assertProblem('could not be read', $this->import(clients: ['remote_pg_dump' => null], access: 'ssh'));
        $this->assertTrue($this->import(clients: ['remote_pg_dump' => null])->ok());
    }

    public function test_dump_only_needs_clients_as_new_as_the_source(): void
    {
        $this->assertTrue($this->dumpOnly(clients: ['pg_dump' => 19, 'pg_restore' => 19])->ok());
        $this->assertProblem('pg_dump on this machine is version 17', $this->dumpOnly(clients: ['pg_dump' => 17]));
        $this->assertProblem('No usable pg_dump on this machine', $this->dumpOnly(clients: ['pg_dump' => null]));
        $this->assertProblem('pg_restore on this machine must be version 18 or newer', $this->dumpOnly(clients: ['pg_restore' => 17]));
        $this->assertProblem('(none was found)', $this->dumpOnly(clients: ['pg_restore' => null]));
    }

    public function test_dump_only_needs_pg_restore_as_new_as_the_pg_dump_that_wrote_the_file(): void
    {
        $this->assertProblem('must be version 18 or newer', $this->dumpOnly(['major' => 16], ['remote_pg_dump' => 18, 'pg_restore' => 17], 'ssh'));
        $this->assertProblem('must be version 18 or newer', $this->dumpOnly(['major' => 16], ['pg_dump' => 18, 'pg_restore' => 17]));
        $this->assertProblem('pg_dump on the ssh host is version 17', $this->dumpOnly(clients: ['remote_pg_dump' => 17], access: 'ssh'));
        $this->assertProblem('No usable pg_dump on the ssh host', $this->dumpOnly(clients: ['remote_pg_dump' => null], access: 'ssh'));
        $this->assertTrue($this->dumpOnly(clients: ['pg_dump' => null, 'psql' => null], access: 'ssh')->ok());
    }

    public function test_a_session_that_is_not_read_only_is_refused(): void
    {
        foreach ($this->both(['read_only' => false]) as $result) {
            $this->assertProblem('Use the direct host of the source database, not a pooler', $result);
        }
    }

    public function test_unreadable_objects_are_listed(): void
    {
        $unreadable = ['schemas' => ['billing'], 'tables' => ['app.a', 'app.b'], 'sequences' => ['app.s'], 'large_objects' => 2];
        foreach ($this->both(['unreadable' => $unreadable]) as $result) {
            $this->assertProblem("schemas: billing\ntables: app.a, app.b\nsequences: app.s\nAs a superuser on the source: GRANT pg_read_all_data TO \"reader\";", $result);
            $this->assertProblem('cannot read 2 large object(s)', $result);
        }
    }

    public function test_long_lists_are_cut(): void
    {
        $tables = array_map(static fn (int $i): string => "t{$i}", range(1, 25));
        $this->assertProblem('t20 and 5 more', $this->import(['rls_tables' => $tables]));
    }

    public function test_row_level_security_is_refused_with_the_fix(): void
    {
        foreach ($this->both(['rls_tables' => ['app.documents', 'billing.private_notes']]) as $result) {
            $this->assertProblem('app.documents, billing.private_notes', $result);
            $this->assertProblem('recommended: pg_read_all_data plus BYPASSRLS', $result);
            $this->assertProblem('not enough where FORCE ROW LEVEL SECURITY is set', $result);
            $this->assertProblem('ALTER ROLE "reader" BYPASSRLS;', $result);
        }
    }

    public function test_unknown_row_level_security_is_refused(): void
    {
        foreach ([null, 'x', false, [null], ['a' => 'b']] as $value) {
            foreach ($this->both(['rls_tables' => $value]) as $result) {
                $this->assertProblem('[rls_tables] from the source', $result);
            }
        }
    }

    public function test_missing_roles_come_with_sql(): void
    {
        $result = $this->import(
            [
                'required_roles' => ['app_owner', 'new"role', 'group'],
                'roles' => ['app_owner' => self::ROLE, 'elsewhere' => self::ROLE,
                    'new"role' => ['bypassrls' => true, 'search_path' => "app, 'x"] + self::ROLE,
                    'group' => ['login' => false, 'inherit' => false] + self::ROLE],
                'memberships' => [['group', 'app_owner'], ['new"role', 'group'], ['pg_monitor', 'new"role'], ['group', 'elsewhere'], ['vendor', 'group']],
            ],
        );

        $this->assertCount(1, $result->problems);
        $this->assertStringContainsString('lacks roles the source database uses: new"role, group', $result->problems[0]);
        $this->assertStringEndsWith(implode("\n", [
            '',
            'CREATE ROLE "new""role" LOGIN BYPASSRLS INHERIT;',
            "BEGIN; SELECT set_config('search_path', E'app, ''x'::text, true); ALTER ROLE \"new\"\"role\" SET search_path FROM CURRENT; COMMIT;",
            'CREATE ROLE "group" NOLOGIN NOINHERIT;',
            'GRANT "group" TO "app_owner";',
            'GRANT "new""role" TO "group";',
            'GRANT "pg_monitor" TO "new""role";',
        ]), $result->problems[0]);
        $this->assertStringNotContainsStringIgnoringCase("PASSWORD '", $result->problems[0]);
        $this->assertSame(['On the source, role [group] is a member of [vendor]; locally it is not.'], $result->warnings);
    }

    public function test_database_roles_matter_only_when_there_is_no_local_database(): void
    {
        $source = ['database_roles' => ['app_owner', 'db_only'], 'roles' => ['app_owner' => self::ROLE, 'db_only' => self::ROLE]];

        $this->assertTrue($this->import($source)->ok());
        $this->assertProblem('CREATE ROLE "db_only"', $this->import($source, ['database' => null]));
    }

    public function test_numeric_role_names(): void
    {
        $source = ['required_roles' => ['123'], 'roles' => ['123' => self::ROLE]];
        $this->assertProblem('CREATE ROLE "123"', $this->import($source));
        $this->assertTrue($this->import($source, ['roles' => ['123' => self::ROLE, 'app_owner' => self::ROLE]])->ok());
    }

    public function test_missing_extensions_are_refused(): void
    {
        $this->assertProblem('lacks extensions the source database uses: postgis, vector', $this->import(['extensions' => ['hstore', 'postgis', 'vector']]));
        $this->assertTrue($this->dumpOnly(['extensions' => ['postgis']])->ok());
    }

    public function test_admin_must_be_superuser(): void
    {
        $this->assertProblem('[local_root] is not a superuser', $this->import(local: ['superuser' => false]));
    }

    #[DataProvider('blockers')]
    public function test_local_database_blockers(string $key, string $words): void
    {
        $result = $this->import(local: [$key => ['one', 'two']]);
        $this->assertProblem($words, $result);
        $this->assertProblem('one, two', $result);
    }

    public static function blockers(): array
    {
        return [
            ['prepared_transactions', 'prepared transactions'],
            ['logical_slots', 'logical replication slots'],
            ['subscriptions', 'subscriptions'],
        ];
    }

    public function test_local_guard_is_included(): void
    {
        $this->assertProblem('[10.0.0.5], which is not local', $this->import(local: ['server_addr' => '10.0.0.5']));
        $this->assertTrue($this->import(local: ['server_addr' => '10.0.0.5'], localHosts: ['10.0.0.5'])->ok());
        $this->assertTrue($this->import(local: ['server_addr' => null])->ok());
        $this->assertProblem('Cannot identify the source cluster', $this->import(['system_id' => null]));
        $this->assertProblem('Cannot identify the local cluster', $this->import(local: ['system_id' => null]));
        $this->assertTrue($this->dumpOnly(['system_id' => null])->ok());
    }

    public function test_role_differences_warn(): void
    {
        $this->assertWarning('NOSUPERUSER on the source and SUPERUSER locally', $this->import(local: ['roles' => ['app_owner' => ['superuser' => true] + self::ROLE]]));
        $this->assertWarning('search_path is not set on the source and [app] locally', $this->import(local: ['roles' => ['app_owner' => ['search_path' => 'app'] + self::ROLE]]));
        $this->assertWarning('[app_owner] is a member of [pg_monitor]; locally it is not', $this->import(['memberships' => [['pg_monitor', 'app_owner']]]));
        $this->assertWarning('Locally, role [app_owner] is a member of [pg_monitor]', $this->import(local: ['memberships' => [['pg_monitor', 'app_owner']]]));
        $this->assertSame([], $this->import(['memberships' => [['app_owner', 'some_person']]])->warnings);
    }

    public function test_foreign_servers_cron_and_leftovers_warn(): void
    {
        $this->assertWarning('foreign servers: other_db', $this->import(['foreign_servers' => ['other_db']]));
        $this->assertWarning('pg_cron', $this->import(['pg_cron' => true]));
        $this->assertWarning('mox3sync_abc_old', $this->import(local: ['leftovers' => ['mox3sync_abc_old']]));
    }

    public function test_any_missing_fact_refuses(): void
    {
        foreach (array_keys(self::sourceFacts()) as $key) {
            $facts = self::sourceFacts();
            unset($facts[$key]);
            $this->assertFalse(Preflight::import($facts, self::localFacts(), self::clients(), self::access('ssh'), [])->ok(), "source {$key}");
        }
        foreach (array_diff(array_keys(self::localFacts()), ['user']) as $key) {
            $facts = self::localFacts();
            unset($facts[$key]);
            $this->assertFalse(Preflight::import(self::sourceFacts(), $facts, self::clients(), self::access('ssh'), [])->ok(), "local {$key}");
        }
        foreach (['major', 'user', 'read_only', 'unreadable', 'rls_tables'] as $key) {
            $facts = self::sourceFacts();
            unset($facts[$key]);
            $this->assertFalse(Preflight::dumpOnly($facts, self::clients(), self::access('direct'))->ok(), "dump-only {$key}");
        }
        foreach (array_keys(self::sourceFacts()['unreadable']) as $key) {
            $facts = self::sourceFacts();
            unset($facts['unreadable'][$key]);
            $this->assertFalse(Preflight::dumpOnly($facts, self::clients(), self::access('direct'))->ok(), "unreadable {$key}");
        }
        foreach (array_keys(self::ROLE) as $key) {
            $role = self::ROLE;
            unset($role[$key]);
            $this->assertFalse($this->import(['roles' => ['app_owner' => $role]])->ok(), "source role {$key}");
            $this->assertFalse($this->import(local: ['roles' => ['app_owner' => $role]])->ok(), "local role {$key}");
        }
        $this->assertFalse($this->import(['roles' => []])->ok());
        $this->assertFalse($this->import(['memberships' => [['one']]])->ok());
        $this->assertFalse($this->import(local: ['database' => []])->ok());
        $this->assertFalse(Preflight::import([], [], [], self::access('direct'), [])->ok());
        $this->assertFalse(Preflight::dumpOnly([], [], self::access('direct'))->ok());
    }

    private static function sourceFacts(): array
    {
        return [
            'major' => 18, 'user' => 'reader', 'read_only' => true, 'has_public' => true,
            'required_roles' => ['app_owner'], 'database_roles' => ['app_owner'],
            'roles' => ['app_owner' => self::ROLE], 'memberships' => [],
            'database' => ['encoding' => 'UTF8'],
            'unreadable' => ['schemas' => [], 'tables' => [], 'sequences' => [], 'large_objects' => 0],
            'rls_tables' => [], 'extensions' => ['hstore'], 'foreign_servers' => [], 'pg_cron' => false,
            'inventory' => ['schema app owner app_owner'], 'system_id' => '111',
        ];
    }

    private static function localFacts(): array
    {
        return [
            'major' => 18, 'user' => 'local_root', 'superuser' => true, 'server_addr' => '127.0.0.1',
            'roles' => ['app_owner' => self::ROLE, 'pg_monitor' => ['login' => false] + self::ROLE], 'memberships' => [],
            'available_extensions' => ['hstore'], 'database' => ['oid' => 16400],
            'prepared_transactions' => [], 'logical_slots' => [], 'subscriptions' => [], 'connections' => [], 'leftovers' => [],
            'system_id' => '222',
        ];
    }

    private static function clients(): array
    {
        return ['psql' => 18, 'pg_dump' => 18, 'pg_restore' => 18, 'remote_pg_dump' => 18];
    }

    private static function access(string $access): AccessSettings
    {
        return new AccessSettings($access, '127.0.0.1', 5432, 'reader', 'x', 'app', 'deploy@example.com', '127.0.0.1:5432', 5433, 'pgsql');
    }

    private function import(array $source = [], array $local = [], array $clients = [], string $access = 'direct', array $localHosts = []): PreflightResult
    {
        return Preflight::import($source + self::sourceFacts(), $local + self::localFacts(), $clients + self::clients(), self::access($access), $localHosts);
    }

    private function dumpOnly(array $source = [], array $clients = [], string $access = 'direct'): PreflightResult
    {
        return Preflight::dumpOnly($source + self::sourceFacts(), $clients + self::clients(), self::access($access));
    }

    /** @return list<PreflightResult> */
    private function both(array $source): array
    {
        return [$this->import($source), $this->dumpOnly($source)];
    }

    private function assertProblem(string $needle, PreflightResult $result): void
    {
        $this->assertFalse($result->ok());
        $this->assertStringContainsString($needle, implode("\n\n", $result->problems));
    }

    private function assertWarning(string $needle, PreflightResult $result): void
    {
        $this->assertSame([], $result->problems);
        $this->assertStringContainsString($needle, implode("\n", $result->warnings));
    }
}
