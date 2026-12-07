<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\Postgres\LocalGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LocalGuardTest extends TestCase
{
    private function target(string $host = '127.0.0.1', string $db = 'app', string $access = 'direct'): AccessSettings
    {
        return new AccessSettings($access, $host, 5432, 'u', 'p', $db, driver: 'pgsql');
    }

    private function config(?AccessSettings $t = null, string $env = 'local', array $hosts = [], string $maint = 'postgres'): array
    {
        return LocalGuard::configProblems($env, $t ?? $this->target(), $hosts, $maint);
    }

    public function test_plain_local_target_passes(): void
    {
        $this->assertSame([], $this->config());
    }

    #[DataProvider('productionEnvs')]
    public function test_production_env_refused(string $env): void
    {
        $this->assertNotSame([], $this->config(null, $env));
    }

    public static function productionEnvs(): array
    {
        return [['production'], ['Production'], ['PRODUCTION'], ['prod'], ['PROD'], [' production ']];
    }

    public function test_other_envs_pass(): void
    {
        foreach (['local', 'testing', 'staging', 'development', ''] as $env) {
            $this->assertSame([], $this->config(null, $env), $env);
        }
    }

    #[DataProvider('nonDirect')]
    public function test_non_direct_access_refused(string $access): void
    {
        $this->assertNotSame([], $this->config($this->target('127.0.0.1', 'app', $access)));
    }

    public static function nonDirect(): array
    {
        return [['ssh'], ['tunnel']];
    }

    #[DataProvider('loopbackHosts')]
    public function test_loopback_hosts_pass(string $host): void
    {
        $this->assertSame([], $this->config($this->target($host)), $host);
    }

    public static function loopbackHosts(): array
    {
        return [[''], ['/var/run/postgresql'], ['localhost'], ['LOCALHOST'], ['127.0.0.1'], ['127.0.0.2'], ['127.255.255.254'],
            ['::1'], ['[::1]'], ['0:0:0:0:0:0:0:1'], ['::ffff:127.0.0.1'], ['::ffff:127.9.9.9'], [' 127.0.0.1 ']];
    }

    #[DataProvider('nonLoopbackHosts')]
    public function test_non_loopback_hosts_refused(string $host): void
    {
        $this->assertNotSame([], $this->config($this->target($host)), $host);
    }

    public static function nonLoopbackHosts(): array
    {
        return [['127.0.0.1.evil.com'], ['localhost.evil.com'], ['evil-localhost'], ['127.1.evil'], ['127.1'], ['0.0.0.0'], ['::'],
            ['127.0.0.1,db.example.com'], ['db.example.com,127.0.0.1'], ['localhost,10.0.0.5'], ['10.0.0.5'], ['128.0.0.1'],
            ['::ffff:10.0.0.1'], ['::2'], ['db.example.com'], ['127.0.0.1 evil'], ['*']];
    }

    public function test_local_hosts_match_exactly_case_insensitive_and_trimmed(): void
    {
        $this->assertSame([], $this->config($this->target('Postgres'), 'local', [' postgres ']));
        $this->assertSame([], $this->config($this->target('host.docker.internal'), 'local', ['host.docker.internal']));
    }

    public function test_local_hosts_have_no_wildcards_or_partial_matches(): void
    {
        $this->assertNotSame([], $this->config($this->target('db.example.com'), 'local', ['*']));
        $this->assertNotSame([], $this->config($this->target('db.example.com'), 'local', ['*.example.com']));
        $this->assertNotSame([], $this->config($this->target('db.example.com'), 'local', ['example.com']));
        $this->assertNotSame([], $this->config($this->target('db.example.com'), 'local', ['db.example.com.evil']));
    }

    public function test_blank_local_hosts_entries_are_ignored(): void
    {
        $this->assertNotSame([], $this->config($this->target('db.example.com'), 'local', ['', '  ']));
        // a blank target host is the default socket, never matched through local_hosts
        $this->assertSame([], $this->config($this->target(' '), 'local', ['']));
    }

    #[DataProvider('forbiddenDatabases')]
    public function test_forbidden_database_names_refused(string $db): void
    {
        $this->assertNotSame([], $this->config($this->target('127.0.0.1', $db)), $db);
    }

    public static function forbiddenDatabases(): array
    {
        return [[''], ['postgres'], ['Postgres'], ['template0'], ['template1'], ['mox3sync_abc_new'], ['MOX3SYNC_x'], ['mox3sync_']];
    }

    public function test_maintenance_database_is_forbidden(): void
    {
        $this->assertNotSame([], $this->config($this->target('127.0.0.1', 'admin'), 'local', [], 'admin'));
        $this->assertSame([], $this->config($this->target('127.0.0.1', 'admin'), 'local', [], 'postgres'));
    }

    public function test_every_problem_is_reported(): void
    {
        $p = $this->config($this->target('db.example.com', 'postgres', 'ssh'), 'production');
        $this->assertGreaterThanOrEqual(4, count($p));
    }

    public function test_null_server_addr_is_a_socket_and_fine(): void
    {
        $this->assertSame([], LocalGuard::serverProblems([], null, '111', '222'));
    }

    #[DataProvider('loopbackAddrs')]
    public function test_loopback_server_addrs_pass(string $addr): void
    {
        $this->assertSame([], LocalGuard::serverProblems([], $addr, '111', '222'), $addr);
    }

    public static function loopbackAddrs(): array
    {
        return [['127.0.0.1'], ['127.0.0.1/32'], ['127.4.5.6'], ['::1'], ['::1/128'], ['::ffff:127.0.0.1'], ['::ffff:127.0.0.1/128']];
    }

    #[DataProvider('remoteAddrs')]
    public function test_remote_server_addrs_refused(string $addr): void
    {
        $this->assertNotSame([], LocalGuard::serverProblems([], $addr, '111', '222'), $addr);
    }

    public static function remoteAddrs(): array
    {
        return [['10.0.0.5'], ['10.0.0.5/32'], ['203.0.113.9'], ['2001:db8::1/128'], ['::ffff:10.0.0.1'], ['0.0.0.0'], ['127.0.0.1.evil.com']];
    }

    public function test_server_addr_in_local_hosts_passes(): void
    {
        $this->assertSame([], LocalGuard::serverProblems(['172.17.0.2'], '172.17.0.2/32', '111', '222'));
    }

    public function test_null_source_id_refused_with_own_message(): void
    {
        $p = LocalGuard::serverProblems([], null, null, '222');
        $this->assertCount(1, $p);
        $this->assertStringContainsString('source', $p[0]);
        $this->assertStringContainsString('pg_control_system()', $p[0]);
        $this->assertStringContainsString('--dump-only still works', $p[0]);
    }

    public function test_empty_local_id_refused_with_own_message(): void
    {
        $p = LocalGuard::serverProblems([], null, '111', '');
        $this->assertCount(1, $p);
        $this->assertStringContainsString('local', $p[0]);
        $this->assertStringContainsString('pg_control_system()', $p[0]);
        $this->assertStringContainsString('--dump-only still works', $p[0]);
    }

    public function test_both_ids_missing_gives_two_messages(): void
    {
        $p = LocalGuard::serverProblems([], null, '', null);
        $this->assertCount(2, $p);
        $this->assertNotSame($p[0], $p[1]);
    }

    public function test_equal_ids_refused_as_same_cluster(): void
    {
        $p = LocalGuard::serverProblems([], '127.0.0.1', '7001', '7001');
        $this->assertCount(1, $p);
        $this->assertStringContainsString('same cluster', $p[0]);
    }

    public function test_different_ids_pass(): void
    {
        $this->assertSame([], LocalGuard::serverProblems([], '127.0.0.1', '7001', '7002'));
    }

    public function test_source_over_ssh_at_loopback_same_db_name_accepted_when_ids_differ(): void
    {
        // The source is reached over ssh at 127.0.0.1:5432 (remote machine's loopback); the
        // target is 127.0.0.1:5432 with the same database name. The guard never sees the source.
        $target = $this->target('127.0.0.1', 'app');
        $this->assertSame([], $this->config($target));
        $this->assertSame([], LocalGuard::serverProblems([], '127.0.0.1', '7001', '7002'));
    }

    public function test_source_over_ssh_at_loopback_same_db_name_refused_when_ids_match(): void
    {
        $target = $this->target('127.0.0.1', 'app');
        $this->assertSame([], $this->config($target));
        $problems = LocalGuard::serverProblems([], '127.0.0.1', '7001', '7001');
        $this->assertCount(1, $problems);
        $this->assertStringContainsString('same cluster', $problems[0]);
    }

    public function test_a_socket_path_followed_by_another_host_is_not_local(): void
    {
        $target = new AccessSettings('direct', '/tmp,db.example.com', 5432, 'u', 'p', 'app', driver: 'pgsql');

        $this->assertNotSame([], LocalGuard::configProblems('local', $target, [], 'postgres'));
    }
}
