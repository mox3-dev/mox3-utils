<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\PgCommands;
use Mox3\Utils\DbSync\Postgres\PgEndpoint;
use PHPUnit\Framework\TestCase;

class PgCommandsTest extends TestCase
{
    public function test_env(): void
    {
        $env = PgCommands::env(new PgEndpoint('h', 5433, 'u', 'secret', 'd', 'verify-full', '/c', '/k', '/r'), '/pass', true);
        ksort($env);

        $this->assertSame([
            'PGAPPNAME' => 'mox3-utils',
            'PGCLIENTENCODING' => 'UTF8',
            'PGCONNECT_TIMEOUT' => '10',
            'PGDATABASE' => 'd',
            'PGHOST' => 'h',
            'PGOPTIONS' => '-c default_transaction_read_only=on',
            'PGPASSFILE' => '/pass',
            'PGPORT' => '5433',
            'PGSSLCERT' => '/c',
            'PGSSLKEY' => '/k',
            'PGSSLMODE' => 'verify-full',
            'PGSSLROOTCERT' => '/r',
            'PGUSER' => 'u',
        ], $env);
    }

    public function test_env_leaves_out_unset_values(): void
    {
        $env = PgCommands::env(new PgEndpoint('', 5432, 'u', '', 'd'), '/pass', false);

        foreach (['PGHOST', 'PGOPTIONS', 'PGSSLMODE', 'PGSSLCERT', 'PGSSLKEY', 'PGSSLROOTCERT'] as $name) {
            $this->assertArrayNotHasKey($name, $env);
        }
    }

    public function test_arguments(): void
    {
        $this->assertSame(['/b/psql', '-X', '-w', '-q', '-A', '-t', '-v', 'ON_ERROR_STOP=1'], PgCommands::psqlArgs('/b/psql'));
        $this->assertSame(['pg_dump', '-w', '-Fc', '--no-subscriptions', '--lock-wait-timeout=30000'], PgCommands::dumpArgs('pg_dump', false));
        $this->assertSame(['pg_dump', '-w', '-Fc', '--no-subscriptions', '--lock-wait-timeout=30000', '--data-only', '-f', '/f'], PgCommands::dumpArgs('pg_dump', true, '/f'));
        $this->assertSame(['pg_restore', '-w', '--exit-on-error', '--no-tablespaces', '-d', 'x', '/f'], PgCommands::restoreArgs('pg_restore', '/f', 'x'));
        $this->assertSame(['pg_restore', '-f', '/dev/null', '/f'], PgCommands::verifyArgs('pg_restore', '/f'));
        $this->assertSame(['ssh', '-o', 'StrictHostKeyChecking=accept-new', '--', 'me@host', 'bash', '-s'], PgCommands::sshArgs('me@host'));
    }

    public function test_restore_refuses_a_connection_string_as_database(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PgCommands::restoreArgs('pg_restore', '/f', 'host=production');
    }

    public function test_sql_sets_the_search_path_once(): void
    {
        $sql = "SET search_path = pg_catalog;\nSELECT 1;";

        $this->assertSame($sql, PgCommands::sql('SELECT 1;'));
        $this->assertSame($sql, PgCommands::sql($sql));
    }
}
