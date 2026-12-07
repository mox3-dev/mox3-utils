<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\Postgres\PgEndpoint;
use PHPUnit\Framework\TestCase;

class PgEndpointTest extends TestCase
{
    private function access(string $access): AccessSettings
    {
        return new AccessSettings($access, 'db.internal', 5433, 'u', 'p', 'app', 'user@host', 'db.internal:5433', 15432,
            'pgsql', 'verify-full', '/c', '/k', '/r');
    }

    public function test_direct_keeps_host_port_and_certificates(): void
    {
        $this->assertEquals(
            new PgEndpoint('db.internal', 5433, 'u', 'p', 'app', 'verify-full', '/c', '/k', '/r'),
            PgEndpoint::fromAccess($this->access('direct')),
        );
    }

    public function test_tunnel_uses_the_local_end(): void
    {
        $e = PgEndpoint::fromAccess($this->access('tunnel'));

        $this->assertSame(['127.0.0.1', 15432, '/r'], [$e->host, $e->port, $e->sslrootcert]);
    }

    public function test_ssh_uses_the_remote_view_and_only_sslmode(): void
    {
        $this->assertEquals(
            new PgEndpoint('db.internal', 5433, 'u', 'p', 'app', 'verify-full'),
            PgEndpoint::fromAccess($this->access('ssh')),
        );
    }

    public function test_copies_change_only_what_they_name(): void
    {
        $e = new PgEndpoint('h', 1, 'u', 'p', 'd', 'require', '/c', '/k', '/r');

        $this->assertEquals(new PgEndpoint('h', 1, 'u', 'p', 'x', 'require', '/c', '/k', '/r'), $e->withDatabase('x'));
        $this->assertEquals(new PgEndpoint('h', 1, 'a', 'b', 'd', 'require', '/c', '/k', '/r'), $e->withCredentials('a', 'b'));
    }
}
