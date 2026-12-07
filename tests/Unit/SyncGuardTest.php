<?php

namespace Mox3\Utils\Tests\Unit;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\SyncGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SyncGuardTest extends TestCase
{
    private static function direct(string $host, int $port = 3306): AccessSettings
    {
        return new AccessSettings('direct', $host, $port, 'u', 'p', 'app');
    }

    private static function ssh(string $ssh, string $host = '127.0.0.1'): AccessSettings
    {
        return new AccessSettings('ssh', $host, 3306, 'u', 'p', 'app', $ssh);
    }

    private static function tunnel(string $ssh, string $remote, int $localPort = 13306): AccessSettings
    {
        return new AccessSettings('tunnel', '127.0.0.1', 3306, 'u', 'p', 'app', $ssh, $remote, $localPort);
    }

    public function test_production_environment_names(): void
    {
        foreach (['production', 'Production', 'PROD', 'prod', ' production '] as $env) {
            $this->assertNotNull(SyncGuard::productionRefusal('local', $env), $env);
            $this->assertNotNull(SyncGuard::productionRefusal($env, 'local'), $env);
        }
        $this->assertNull(SyncGuard::productionRefusal('local', 'testing', 'staging', ''));
    }

    public static function hosts(): array
    {
        return [
            ['127.0.0.1', true], ['127.8.0.1', true], ['localhost', true], ['LOCALHOST', true], ['::1', true],
            ['0:0:0:0:0:0:0:1', true], ['', true], ['/tmp/mysql.sock', true],
            ['10.0.0.5', false], ['db.example.com', false], ['127.0.0.1.example.com', false],
            ['localhost.example.com', false], ['mysql', false], ['0.0.0.0', false], ['127.1', false],
            ['/tmp,db.example.com', false], ['localhost,db.example.com', false], ['::2', false],
        ];
    }

    #[DataProvider('hosts')]
    public function test_local_hosts(string $host, bool $local): void
    {
        $this->assertSame($local, SyncGuard::localTargetRefusal(self::direct($host), []) === null);
    }

    public function test_configured_local_hosts_match_whole_names_only(): void
    {
        $this->assertNull(SyncGuard::localTargetRefusal(self::direct('MySQL'), ['mysql']));
        $this->assertNotNull(SyncGuard::localTargetRefusal(self::direct('mysql.prod'), ['mysql']));
        $this->assertNotNull(SyncGuard::localTargetRefusal(self::direct('db.example.com'), [true, '*', null]));
        $this->assertStringContainsString('mox3-utils.local_hosts', SyncGuard::localTargetRefusal(self::direct('mysql'), []));
    }

    public function test_tunnel_and_ssh_targets_are_never_local_whatever_is_listed(): void
    {
        $this->assertNotNull(SyncGuard::localTargetRefusal(self::tunnel('b', '127.0.0.1:3306'), ['127.0.0.1']));
        $this->assertNotNull(SyncGuard::localTargetRefusal(self::ssh('f@h'), ['127.0.0.1']));
    }

    public function test_push_targets_must_be_listed_by_exact_name(): void
    {
        $this->assertNull(SyncGuard::pushTargetRefusal('staging', ['staging']));
        foreach ([[], ['Staging'], [true], [0], ['*'], ['staging2']] as $list) {
            $this->assertStringContainsString('mox3-utils.push_remote_targets', (string) SyncGuard::pushTargetRefusal('staging', $list));
        }
    }

    public static function servers(): array
    {
        $local = self::direct('127.0.0.1');

        return [
            // The normal case: the server's own loopback is not this machine's.
            'ssh to local' => [self::ssh('forge@prod'), $local, false],
            'ssh with a public db host to local' => [self::ssh('forge@prod', 'db.example.com'), $local, false],
            'tunnel to a remote loopback, to local' => [self::tunnel('forge@prod', '127.0.0.1:3306'), $local, false],
            'direct to local' => [self::direct('db.example.com'), $local, false],
            'tunnel to tunnel' => [self::tunnel('b', 'prod.db:3306'), self::tunnel('b', 'staging.db:3306', 13307), false],

            'direct, same host' => [self::direct('DB.example.com'), self::direct('db.example.com'), true],
            'direct, loopback spelled two ways' => [self::direct('localhost'), $local, true],
            'direct, other port' => [self::direct('127.0.0.1', 3307), $local, false],
            'tunnel and direct' => [self::tunnel('b', 'db.internal:3306'), self::direct('db.internal'), true],
            'tunnel remote without a port' => [self::tunnel('b', 'db.internal'), self::direct('db.internal'), true],
            'ssh and tunnel into one server' => [self::ssh('forge@prod'), self::tunnel('root@PROD', '127.0.0.1:3306'), true],
            'ssh and direct to one server' => [self::ssh('forge@prod'), self::direct('prod'), true],
            'ssh whose config names the target' => [self::ssh('forge@prod', 'db.example.com'), self::direct('db.example.com'), true],
            'tunnels via one server to its loopback' => [self::tunnel('a@prod', 'localhost:3306'), self::tunnel('b@prod', '127.0.0.1', 13307), true],
            'tunnels via two servers to their loopbacks' => [self::tunnel('a@one', '127.0.0.1:3306'), self::tunnel('a@two', '127.0.0.1:3306', 13307), false],
        ];
    }

    #[DataProvider('servers')]
    public function test_same_database_on_the_same_server(AccessSettings $source, AccessSettings $target, bool $refused): void
    {
        $this->assertSame($refused, SyncGuard::overwriteRefusal($source, $target, [['app', 'app']]) !== null);
        $this->assertNull(SyncGuard::overwriteRefusal($source, $target, [['app', 'copy']]));
    }

    public function test_every_target_is_checked_against_every_source(): void
    {
        $s = self::direct('127.0.0.1');
        $this->assertNotNull(SyncGuard::overwriteRefusal($s, $s, [['a', 'x'], ['b', 'b']]));
        // The first job would drop the second job's source.
        $this->assertNotNull(SyncGuard::overwriteRefusal($s, $s, [['a', 'b'], ['b', 'c']]));
        // MySQL on macOS and Windows ignores case in database names.
        $this->assertNotNull(SyncGuard::overwriteRefusal($s, $s, [['App', 'app']]));
    }

    public function test_target_that_would_be_reached_through_the_source_tunnel(): void
    {
        $source = self::tunnel('b', 'prod.db:3306', 13306);
        $pairs = [['app', 'other']];
        $this->assertNotNull(SyncGuard::overwriteRefusal($source, self::direct('127.0.0.1', 13306), $pairs));
        $this->assertNotNull(SyncGuard::overwriteRefusal($source, self::tunnel('b', 'staging.db:3306', 13306), $pairs));
        $this->assertNotNull(SyncGuard::overwriteRefusal(self::direct('127.0.0.1', 13306), self::tunnel('b', 'staging.db', 13306), $pairs));
        // One tunnel used for both ends goes where both say it goes.
        $this->assertNull(SyncGuard::overwriteRefusal($source, $source, $pairs));
        // An ssh source's host and port are the server's, not this machine's.
        $this->assertNull(SyncGuard::overwriteRefusal(self::ssh('f@h'), self::tunnel('b', 'staging.db', 3306), $pairs));
    }
}
