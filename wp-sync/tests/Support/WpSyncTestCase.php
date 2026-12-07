<?php

namespace Mox3\WpSync\Tests\Support;

use PHPUnit\Framework\TestCase;

abstract class WpSyncTestCase extends TestCase
{
    protected Harness $h;

    protected function setUp(): void
    {
        if ($missing = Harness::missing()) {
            $this->markTestSkipped($missing);
        }
        $this->h = Harness::get();
        $this->h->reset();
    }

    /** @param array{code: int, out: string, err: string} $result */
    protected function assertFails(array $result, string $message): void
    {
        $this->assertNotSame(0, $result['code'], $result['out'].$result['err']);
        $this->assertStringContainsString($message, $result['out'].$result['err']);
    }

    /** @param array{code: int, out: string, err: string} $result */
    protected function assertWorks(array $result): void
    {
        $this->assertSame(0, $result['code'], $result['out'].$result['err']);
    }
}
