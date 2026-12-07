<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\ConnectionConfig;
use PHPUnit\Framework\TestCase;

class ConnectionConfigTest extends TestCase
{
    public function test_parse_returns_config_unchanged_without_url(): void
    {
        $cfg = ['driver' => 'pgsql', 'host' => 'h', 'database' => 'd'];
        $this->assertSame($cfg, ConnectionConfig::parse($cfg));
    }

    public function test_parse_resolves_postgres_scheme(): void
    {
        $r = ConnectionConfig::parse(['url' => 'postgres://u:p%40ss@db.example.com:6543/appdb?sslmode=require']);

        $this->assertSame('pgsql', $r['driver']);
        $this->assertSame('db.example.com', $r['host']);
        $this->assertSame(6543, $r['port']);
        $this->assertSame('u', $r['username']);
        $this->assertSame('p@ss', $r['password']);
        $this->assertSame('appdb', $r['database']);
        $this->assertSame('require', $r['sslmode']);
        $this->assertArrayNotHasKey('url', $r);
    }

    public function test_parse_resolves_postgresql_scheme(): void
    {
        $r = ConnectionConfig::parse(['url' => 'postgresql://u:p@h/d']);
        $this->assertSame('pgsql', $r['driver']);
        $this->assertSame('d', $r['database']);
    }

    public function test_problems_is_empty_for_a_plain_config(): void
    {
        $this->assertSame([], ConnectionConfig::problems('production', [
            'driver' => 'pgsql', 'host' => 'h', 'database' => 'd',
        ]));
    }

    public function test_problems_refuses_read_and_write_keys(): void
    {
        $p = ConnectionConfig::problems('production', [
            'driver' => 'pgsql', 'database' => 'd', 'read' => ['host' => 'a'], 'write' => ['host' => 'b'],
        ]);

        $this->assertCount(2, $p);
        $this->assertStringContainsString('production', $p[0]);
        $this->assertStringContainsString('read', $p[0]);
        $this->assertStringContainsString('write', $p[1]);
    }

    public function test_problems_refuses_array_hosts(): void
    {
        $p = ConnectionConfig::problems('production', ['database' => 'd', 'host' => ['a', 'b']]);

        $this->assertCount(1, $p);
        $this->assertStringContainsString('host', $p[0]);
    }

    public function test_problems_refuses_an_empty_database(): void
    {
        foreach ([[], ['database' => ''], ['database' => null]] as $cfg) {
            $p = ConnectionConfig::problems('production', $cfg);
            $this->assertCount(1, $p);
            $this->assertStringContainsString('database', $p[0]);
        }
    }

    public function test_problems_sees_the_database_inside_a_url(): void
    {
        $this->assertSame([], ConnectionConfig::problems('production', ['url' => 'postgres://u:p@h/d']));
        $this->assertCount(1, ConnectionConfig::problems('production', ['url' => 'postgres://u:p@h']));
    }

    public function test_problems_sees_array_hosts_inside_a_url_free_config_only(): void
    {
        $this->assertCount(1, ConnectionConfig::problems('x', ['database' => 'd', 'host' => ['a']]));
    }
}
