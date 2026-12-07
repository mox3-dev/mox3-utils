<?php

namespace Mox3\Utils\Tests\Unit;

use Mox3\Utils\DbSync\LocalListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The fixtures are `lsof -Fpcn` output. */
class LocalListenerTest extends TestCase
{
    private static function find(string $lsof, string $args = '', string $host = '127.0.0.1'): ?string
    {
        return LocalListener::findTunnel($host, $lsof, static fn (int $pid): string => $args);
    }

    /** @return array<string, array{0:string, 1:string, 2:string}> */
    public static function tunnels(): array
    {
        return [
            'ssh, arguments unreadable' => ['ssh', '', 'ssh'],
            'ssh -L' => ['ssh', 'ssh -f -N -L 3306:db.internal:3306 forge@prod.invalid', 'ssh'],
            'ssh control master' => ['ssh', 'ssh: /Users/me/.ssh/cm-prod [mux]', 'ssh'],
            'ssh naming a VM path in its arguments' => ['ssh', 'ssh -L 3306:db:3306 -F /Users/me/.lima/default/ssh.sock [mux]', 'ssh'],
            'reverse forward' => ['sshd-session', 'sshd-session: me', 'sshd'],
            'versioned download' => ['cloud-sql-proxy', '/opt/cloud-sql-proxy.darwin.arm64 proj:r:db', 'cloud-sql-proxy'],
            'version 1 name' => ['cloud_sql_proxy', '', 'cloud-sql-proxy'],
            'name cut to 15 characters' => ['session-manager', '', 'session-manager-plugin'],
            'full name only in the arguments' => ['main', '/usr/local/bin/kubectl port-forward svc/mysql 3306', 'kubectl'],
        ];
    }

    #[DataProvider('tunnels')]
    public function test_tunnels_are_named(string $command, string $args, string $name): void
    {
        $this->assertSame("{$name} (process 42)", self::find("p42\nc{$command}\nf5\nn127.0.0.1:3306\n", $args));
    }

    /** @return array<string, array{0:string, 1:string}> */
    public static function databases(): array
    {
        return [
            'MySQL' => ['mysqld', '/opt/homebrew/opt/mysql/bin/mysqld --port=3306'],
            'MariaDB' => ['mariadbd', '/usr/sbin/mariadbd'],
            'Docker Desktop' => ['com.docke', '/Applications/Docker.app/Contents/MacOS/com.docker.backend services'],
            'Docker on Linux' => ['docker-proxy', '/usr/bin/docker-proxy -proto tcp -host-port 3306'],
            'OrbStack' => ['OrbStack\x20Helper', '/Applications/OrbStack.app/Contents/Frameworks/OrbStack Helper.app/Contents/MacOS/OrbStack Helper vmgr'],
            'Lima gRPC forward' => ['limactl', 'limactl hostagent --pidfile x default'],
            'Podman' => ['gvproxy', '/opt/podman/bin/gvproxy -mtu 1500'],
        ];
    }

    #[DataProvider('databases')]
    public function test_local_databases_are_not_tunnels(string $command, string $args): void
    {
        $this->assertNull(self::find("p42\nc{$command}\nf5\nn*:3306\n", $args));
    }

    public function test_ssh_forward_of_a_lima_vm_is_local_only_with_its_instance_file(): void
    {
        $dir = sys_get_temp_dir().'/mox3 lima '.bin2hex(random_bytes(4));
        mkdir($dir);
        $lsof = "p42\ncssh\nf5\nn127.0.0.1:3306\n";
        $args = "ssh: {$dir}/ssh.sock [mux]";
        $this->assertNotNull(self::find($lsof, $args));

        touch($dir.'/lima.yaml');
        $this->assertNull(self::find($lsof, $args."\n"));
        $this->assertNotNull(self::find($lsof, "ssh -o ControlPath={$dir}/ssh.sock -L 3306:db:3306 prod"));

        unlink($dir.'/lima.yaml');
        rmdir($dir);
    }

    public function test_any_listener_on_the_port_counts_unless_it_is_on_another_address(): void
    {
        $both = "p1\ncmysqld\nf5\nn127.0.0.1:3306\np2\ncssh\nf6\nn%s:3306\n";
        $this->assertNull(self::find(sprintf($both, '[::1]')));
        $this->assertNull(self::find(sprintf($both, '127.0.0.2')));
        foreach (['*', '0.0.0.0', '[::]', '127.0.0.1', '[::ffff:127.0.0.1]'] as $address) {
            $this->assertNotNull(self::find(sprintf($both, $address)), $address);
        }
        $this->assertNotNull(self::find(sprintf($both, '[::1]'), '', '::1'));
        $this->assertNotNull(self::find(sprintf($both, '[::1]'), '', 'mydb.test'), 'a name may be either');
        // ssh binds both loopbacks, in either order.
        $this->assertNotNull(self::find("p2\ncssh\nf6\nn[::1]:3306\nf7\nn127.0.0.1:3306\n"));
    }

    public function test_nothing_identified_is_not_a_tunnel(): void
    {
        $this->assertNull(self::find(''));
        $this->assertNull(self::find("lsof: garbage\n"));
    }

    public function test_real_lsof_on_a_listener_that_is_not_a_tunnel(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($listener, false), ':'), 1);
        $this->assertNull(LocalListener::tunnelOn('127.0.0.1', $port));
    }

    public function test_which_hosts_listen_here(): void
    {
        foreach (['127.0.0.1', '::1', '127.0.0.9'] as $host) {
            $this->assertTrue(LocalListener::isHere($host), $host);
        }
        // '' and localhost are the socket to the mysql client.
        foreach (['', 'localhost', 'LOCALHOST', '/tmp/mysql.sock', '192.0.2.1', 'db.invalid'] as $host) {
            $this->assertFalse(LocalListener::isHere($host), $host);
        }
    }
}
