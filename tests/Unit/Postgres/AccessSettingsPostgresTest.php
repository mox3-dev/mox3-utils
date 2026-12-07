<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\AccessSettings;
use PHPUnit\Framework\TestCase;

class AccessSettingsPostgresTest extends TestCase
{
    private function env(array $map): callable
    {
        return fn (string $key, mixed $default = null): mixed => $map[$key] ?? $default;
    }

    public function test_mysql_driver_is_the_default_with_no_ssl_fields(): void
    {
        $s = AccessSettings::fromConnection('production', ['host' => 'h', 'database' => 'd'], $this->env([]));

        $this->assertSame('mysql', $s->driver);
        $this->assertSame(3306, $s->port);
        $this->assertNull($s->sslmode);
        $this->assertNull($s->sslcert);
        $this->assertNull($s->sslkey);
        $this->assertNull($s->sslrootcert);
    }

    public function test_pgsql_defaults_port_to_5432_and_reads_ssl_fields(): void
    {
        $s = AccessSettings::fromConnection('production', [
            'driver' => 'pgsql', 'host' => 'h', 'database' => 'd',
            'sslmode' => 'verify-full', 'sslcert' => '/c', 'sslkey' => '/k', 'sslrootcert' => '/r',
        ], $this->env([]));

        $this->assertSame('pgsql', $s->driver);
        $this->assertSame(5432, $s->port);
        $this->assertSame('verify-full', $s->sslmode);
        $this->assertSame('/c', $s->sslcert);
        $this->assertSame('/k', $s->sslkey);
        $this->assertSame('/r', $s->sslrootcert);
    }

    public function test_pgsql_explicit_port_is_kept(): void
    {
        $s = AccessSettings::fromConnection('p', ['driver' => 'pgsql', 'port' => '6543'], $this->env([]));
        $this->assertSame(6543, $s->port);
    }

    public function test_pgsql_tunnel_remote_without_port_gets_5432(): void
    {
        $s = AccessSettings::fromConnection('production', ['driver' => 'pgsql', 'database' => 'd'], $this->env([
            'PRODUCTION_ACCESS' => 'tunnel',
            'PRODUCTION_TUNNEL_SSH' => 'b@h',
            'PRODUCTION_TUNNEL_REMOTE' => 'db.internal',
            'PRODUCTION_TUNNEL_LOCAL_PORT' => '15432',
        ]));

        $this->assertSame('db.internal:5432', $s->tunnelRemote);
        $this->assertSame('db.internal:5432', $s->identity());
    }

    public function test_pgsql_tunnel_remote_with_port_is_untouched(): void
    {
        $s = AccessSettings::fromConnection('production', ['driver' => 'pgsql'], $this->env([
            'PRODUCTION_ACCESS' => 'tunnel', 'PRODUCTION_TUNNEL_REMOTE' => 'db.internal:6000',
        ]));

        $this->assertSame('db.internal:6000', $s->tunnelRemote);
    }

    public function test_mysql_tunnel_remote_without_port_is_untouched(): void
    {
        $s = AccessSettings::fromConnection('production', [], $this->env([
            'PRODUCTION_ACCESS' => 'tunnel', 'PRODUCTION_TUNNEL_REMOTE' => 'db.internal',
        ]));

        $this->assertSame('db.internal', $s->tunnelRemote);
        $this->assertSame('db.internal:3306', $s->identity());
    }

    public function test_pgsql_identity_defaults_to_5432(): void
    {
        $s = new AccessSettings('tunnel', 'h', 5432, 'u', 'p', 'd', 'b@h', 'DB.internal', 15432, driver: 'pgsql');
        $this->assertSame('db.internal:5432', $s->identity());
    }

    public function test_pgsql_ssh_describe_says_postgres(): void
    {
        $s = new AccessSettings('ssh', 'h', 5432, 'u', 'p', 'app', 'me@box', driver: 'pgsql');

        $this->assertSame('app @ me@box (ssh → remote Postgres)', $s->describe());
    }

    public function test_pgsql_ssh_identity_uses_host_and_port(): void
    {
        $s = new AccessSettings('ssh', 'H', 5432, 'u', 'p', 'app', 'Me@Box', driver: 'pgsql');
        $this->assertSame('me@box/h:5432', $s->identity());
    }

    public function test_with_database_carries_driver_and_ssl_fields(): void
    {
        $s = new AccessSettings('direct', 'h', 5432, 'u', 'p', 'a', null, null, null, 'pgsql', 'require', '/c', '/k', '/r');
        $c = $s->withDatabase('b');

        $this->assertSame('b', $c->database);
        $this->assertSame('pgsql', $c->driver);
        $this->assertSame('require', $c->sslmode);
        $this->assertSame('/c', $c->sslcert);
        $this->assertSame('/k', $c->sslkey);
        $this->assertSame('/r', $c->sslrootcert);
    }
}
