<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\Signals;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
class SignalsTest extends TestCase
{
    private const SIGNALS = [SIGINT, SIGTERM, SIGHUP];

    /** @var array<int, mixed> */
    private array $saved = [];

    private bool $async = false;

    protected function setUp(): void
    {
        $this->async = pcntl_async_signals(false);
        foreach (self::SIGNALS as $signal) {
            $this->saved[$signal] = pcntl_signal_get_handler($signal);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }
        pcntl_async_signals($this->async);
    }

    public function test_each_signal_calls_the_handler(): void
    {
        $calls = 0;
        Signals::install(function () use (&$calls): void {
            $calls++;
        });

        foreach (self::SIGNALS as $i => $signal) {
            posix_kill(getmypid(), $signal);
            usleep(1000);
            $this->assertSame($i + 1, $calls);
        }
    }

    public function test_default_handlers_only_during_the_callback(): void
    {
        $signals = Signals::install(static fn () => null);
        $ours = pcntl_signal_get_handler(SIGINT);

        $during = $signals->withDefaults(static fn (): array => array_map(pcntl_signal_get_handler(...), self::SIGNALS));
        $this->assertSame([SIG_DFL, SIG_DFL, SIG_DFL], $during);
        $this->assertSame($ours, pcntl_signal_get_handler(SIGINT));

        try {
            $signals->withDefaults(static fn () => throw new \RuntimeException('x'));
        } catch (\RuntimeException) {
        }
        $this->assertSame($ours, pcntl_signal_get_handler(SIGINT));
    }

    public function test_restore_puts_everything_back(): void
    {
        $handler = static function (): void {};
        foreach (self::SIGNALS as $signal) {
            pcntl_signal($signal, $handler);
        }

        $signals = Signals::install(static fn () => null);
        $this->assertTrue(pcntl_async_signals());
        $signals->restore();

        $this->assertFalse(pcntl_async_signals());
        foreach (self::SIGNALS as $signal) {
            $this->assertSame($handler, pcntl_signal_get_handler($signal));
        }
    }

    public function test_restore_puts_the_async_flag_back(): void
    {
        if (! function_exists('pcntl_async_signals')) {
            $this->markTestSkipped('No pcntl.');
        }
        $before = pcntl_async_signals();

        try {
            foreach ([false, true] as $flag) {
                pcntl_async_signals($flag);
                Signals::install(static fn () => null)->restore();
                $this->assertSame($flag, pcntl_async_signals());
            }
        } finally {
            pcntl_async_signals($before);
        }
    }
}
