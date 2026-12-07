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

    private function config(?AccessSettings $t = null, array $hosts = [], string $maint = 'postgres'): array
    {
        return LocalGuard::configProblems($t ?? $this->target(), $hosts, $maint);
    }

    public function test_plain_local_target_passes(): void
    {
        $this->assertSame([], $this->config());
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
            ['::1'], ['0:0:0:0:0:0:0:1']];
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
        $this->assertSame([], $this->config($this->target('Postgres'), ['postgres']));
        $this->assertSame([], $this->config($this->target('host.docker.internal'), ['host.docker.internal']));
    }

    public function test_local_hosts_have_no_wildcards_or_partial_matches(): void
    {
        $this->assertNotSame([], $this->config($this->target('db.example.com'), ['*']));
        $this->assertNotSame([], $this->config($this->target('db.example.com'), ['*.example.com']));
        $this->assertNotSame([], $this->config($this->target('db.example.com'), ['example.com']));
        $this->assertNotSame([], $this->config($this->target('db.example.com'), ['db.example.com.evil']));
    }

    public function test_blank_local_hosts_entries_are_ignored(): void
    {
        $this->assertNotSame([], $this->config($this->target('db.example.com'), ['', '  ']));
        // a blank target host is the default socket, never matched through local_hosts
    }

    #[DataProvider('forbiddenDatabases')]
    public function test_forbidden_database_names_refused(string $db): void
    {
        $this->assertNotSame([], $this->config($this->target('127.0.0.1', $db)), $db);
    }

    public static function forbiddenDatabases(): array
    {
        return [[''], ['postgres'], ['Postgres'], ['template0'], ['template1'], ['mox3sync_abc_new'], ['MOX3SYNC_x'], ['mox3sync_'],
            [str_repeat('a', 64)], ['host=db.example.com dbname=app'], ['postgres://db.example.com/app']];
    }

    public function test_maintenance_database_is_forbidden(): void
    {
        $this->assertNotSame([], $this->config($this->target('127.0.0.1', 'admin'), [], 'admin'));
        $this->assertSame([], $this->config($this->target('127.0.0.1', 'admin'), [], 'postgres'));
    }

    public function test_every_problem_is_reported(): void
    {
        $p = $this->config($this->target('db.example.com', 'postgres', 'ssh'));
        $this->assertCount(2, $p);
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
        return [['127.0.0.1'], ['127.0.0.1/32'], ['127.4.5.6'], ['::1'], ['::1/128'], ];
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

        $this->assertNotSame([], LocalGuard::configProblems($target, [], 'postgres'));
    }

    public function test_a_port_that_cannot_be_checked_for_a_tunnel_is_refused(): void
    {
        foreach (['127.0.0.1', '::1', 'localhost', 'LOCALHOST'] as $host) {
            $this->assertStringContainsString('lsof is not installed', (string) LocalGuard::tunnelProblem($this->target($host), ''), $host);
        }
        // A socket has no port, and another machine's listeners are not visible from here.
        foreach (['', '/var/run/postgresql', '192.0.2.1'] as $host) {
            $this->assertNull(LocalGuard::tunnelProblem($this->target($host), ''), $host);
        }
    }

    /** @return array<string, array{0: string, 1: string}> a fake lsof, what the guard says ('' for nothing) */
    public static function lsofAnswers(): array
    {
        return [
            'a tunnel' => ["printf 'p99999999\\ncssh\\nf5\\nn127.0.0.1:5432\\n'", 'ssh (process 99999999) is listening'],
            'a server' => ["printf 'p99999999\\ncpostgres\\nf5\\nn127.0.0.1:5432\\n'", ''],
            'nothing listens' => ['exit 1', ''],
            'an error' => ['echo "lsof: no" >&2; exit 1', 'lsof failed'],
            'another exit code' => ['exit 2', 'lsof failed'],
            'part of an answer' => ["printf 'p1\\ncpostgres\\n'; exit 1", 'lsof failed'],
            'killed' => ['kill -9 $$', 'lsof failed'],
            'too slow' => ['exec sleep 20', 'lsof failed'],
        ];
    }

    #[DataProvider('lsofAnswers')]
    public function test_only_an_answer_from_lsof_passes(string $script, string $message): void
    {
        $lsof = sys_get_temp_dir().'/mox3_lsof_'.bin2hex(random_bytes(4));
        file_put_contents($lsof, "#!/bin/sh\n{$script}\n");
        chmod($lsof, 0700);

        try {
            $problem = (string) LocalGuard::tunnelProblem($this->target(), $lsof);
        } finally {
            unlink($lsof);
        }

        $message === '' ? $this->assertSame('', $problem) : $this->assertStringContainsString($message, $problem);
    }

    public function test_an_lsof_that_cannot_start_is_refused(): void
    {
        $this->assertStringContainsString('lsof failed', (string) LocalGuard::tunnelProblem($this->target(), '/nonexistent/lsof'));
    }
}
