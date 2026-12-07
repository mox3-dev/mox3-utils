<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\PgCatalog;
use PHPUnit\Framework\TestCase;

class PgCatalogTest extends TestCase
{
    public function test_literal_escapes_quotes_and_backslashes(): void
    {
        $this->assertSame("E'app'::text", PgCatalog::literal('app'));
        $this->assertSame("E'a''b\\\\'';--'::text", PgCatalog::literal("a'b\\';--"));
        $this->assertSame("E''::text", PgCatalog::literal(''));
    }

    public function test_ident_doubles_quotes(): void
    {
        $this->assertSame('"a""; DROP DATABASE x; --"', PgCatalog::ident('a"; DROP DATABASE x; --'));
    }

    public function test_ident_refuses_an_empty_name(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PgCatalog::ident('');
    }

    public function test_nul_is_refused(): void
    {
        foreach ([PgCatalog::literal(...), PgCatalog::ident(...)] as $quote) {
            try {
                $quote("a\0b");
                $this->fail('NUL accepted');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('NUL', $e->getMessage());
            }
        }
    }

    public function test_decode(): void
    {
        $this->assertSame(['a' => [1, null]], PgCatalog::decode("{\"a\": [1, null]}\n"));
        $this->assertNull(PgCatalog::decode('null'));
        $this->assertSame('99999999999999999999', PgCatalog::decode('99999999999999999999'));
    }

    public function test_decode_refuses_empty_output(): void
    {
        $this->expectExceptionMessage('returned nothing');
        PgCatalog::decode("\n");
    }

    public function test_decode_refuses_noise(): void
    {
        $this->expectExceptionMessage('other than JSON');
        PgCatalog::decode("Welcome!\n{}");
    }

    public function test_source_queries_avoid_catalogs_managed_hosts_hide(): void
    {
        $sql = PgCatalog::sourceFacts().PgCatalog::inventory();

        $this->assertDoesNotMatchRegularExpression('/(FROM|JOIN)\s+(pg_authid|pg_largeobject|pg_user_mapping|pg_subscription)\b/', $sql);
        $this->assertStringNotContainsString('pg_control_system', $sql);
    }
}
