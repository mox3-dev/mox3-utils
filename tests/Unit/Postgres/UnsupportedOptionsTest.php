<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\UnsupportedOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UnsupportedOptionsTest extends TestCase
{
    public function test_no_options_is_fine(): void
    {
        $this->assertSame([], UnsupportedOptions::problems(['dump-only' => true, 'data-only' => true, 'databases' => [], 'trim-table' => []], false));
    }

    #[DataProvider('refused')]
    public function test_each_refused_option_is_named(array $options, bool $logDays, string $name): void
    {
        $problems = UnsupportedOptions::problems($options, $logDays);
        $this->assertCount(1, $problems);
        $this->assertStringContainsString($name, $problems[0]);
    }

    public static function refused(): array
    {
        return [
            'push-remote' => [['push-remote' => true], false, '--push-remote'],
            'target-connection' => [['target-connection' => 'staging'], false, '--target-connection'],
            'databases' => [['databases' => ['a']], false, '--databases'],
            'strip-foreign-keys' => [['strip-foreign-keys' => true], false, '--strip-foreign-keys'],
            'trim-logs' => [['trim-logs' => true], false, '--trim-logs'],
            'read-only-source' => [['read-only-source' => true], false, 'already read-only'],
            'trim-table' => [['trim-table' => ['a:b']], false, '--trim-table'],
            'log-days' => [['log-days' => '30'], true, '--log-days'],
            'data-only' => [['data-only' => true], false, '--data-only'],
        ];
    }

    public function test_log_days_default_is_not_a_refusal(): void
    {
        $this->assertSame([], UnsupportedOptions::problems(['log-days' => '30'], false));
    }

    public function test_every_problem_is_reported(): void
    {
        $this->assertCount(2, UnsupportedOptions::problems(['push-remote' => true, 'trim-logs' => true], false));
    }
}
