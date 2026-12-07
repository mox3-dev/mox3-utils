<?php

namespace Mox3\WpSync\Tests;

use Mox3\WpSync\Dump;
use Mox3\WpSync\Remote;
use Mox3\WpSync\Shell;
use Mox3\WpSync\Urls;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

foreach (['Shell', 'Remote', 'Dump', 'Urls', 'Sync'] as $file) {
    require_once dirname(__DIR__)."/{$file}.php";
}

final class UnitTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        if (! function_exists('pcntl_exec') || ! function_exists('posix_setsid')) {
            $this->markTestSkipped('no pcntl or posix');
        }
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->files, is_file(...)));
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGHUP, SIG_DFL);
        pcntl_signal(SIGQUIT, SIG_DFL);
    }

    public static function badTargets(): array
    {
        return [
            ['-oProxyCommand=touch', 'sites/x'], ['host;id', 'sites/x'], ['a b', 'sites/x'], ["host\n", 'sites/x'], ['', 'sites/x'],
            ['host', 'sites/x;id'], ['host', 'a b'], ['host', '$(id)'], ['host', "x\n"], ['host', '`id`'], ['host', "x'y"],
        ];
    }

    #[DataProvider('badTargets')]
    public function test_remote_refuses_unsafe_targets(string $ssh, string $path): void
    {
        $this->expectException(RuntimeException::class);
        new Remote(new Shell, $ssh, $path);
    }

    public function test_remote_refuses_unsafe_tokens_before_ssh(): void
    {
        $this->expectExceptionMessage('Refusing to send');
        // PATH has no ssh: reaching it would be a different error.
        $path = getenv('PATH');
        putenv('PATH=/nonexistent');
        try {
            (new Remote(new Shell, 'host', 'sites/x'))->dumpStructure('/dev/null/none', ['a;id']);
        } finally {
            putenv("PATH={$path}");
        }
    }

    public function test_a_failed_probe_shows_stdout_safely_and_a_failed_dump_never_does(): void
    {
        $dir = sys_get_temp_dir().'/mwpsr'.bin2hex(random_bytes(4));
        mkdir($dir);
        $this->files[] = "{$dir}/ssh";
        file_put_contents("{$dir}/ssh", "#!/bin/sh\nprintf 'mox3\\ttable\\tprivate\\n\\033[2JERROR: why\\n%0500d' 7\nexit 3\n");
        chmod("{$dir}/ssh", 0700);
        $path = getenv('PATH');
        putenv("PATH={$dir}:{$path}");
        $messages = [];
        $remote = new Remote(new Shell, 'host', 'sites/x');
        foreach ([fn () => $remote->probe('wp_'), fn () => $remote->dump($this->files[] = "{$dir}.sql", [])] as $call) {
            try {
                $call();
            } catch (RuntimeException $e) {
                $messages[] = $e->getMessage();
            }
        }
        putenv("PATH={$path}");
        unlink("{$dir}/ssh");
        rmdir($dir);

        $this->assertStringContainsString('(exit 3): [2JERROR: why 000', $messages[0]);
        $this->assertStringNotContainsString('private', $messages[0]);
        $this->assertStringNotContainsString("\033", $messages[0]);
        $this->assertLessThan(420, strlen($messages[0]));
        $this->assertSame('The production dump failed (exit 3): ', $messages[1]);
    }

    public function test_remote_has_only_reading_methods(): void
    {
        $this->assertSame(['__construct', 'probe', 'dump', 'dumpStructure'], array_map(fn ($m) => $m->name, (new \ReflectionClass(Remote::class))->getMethods(\ReflectionMethod::IS_PUBLIC)));
    }

    private function file(string $content): string
    {
        return tap_file($this->files, $content);
    }

    private const GOOD = "-- MySQL dump 10.13  Distrib 5.7.44\nCREATE TABLE `wp_options` (\n);\nINSERT INTO `wp_options` VALUES ('a\\nUSE x');\n-- Dump completed on 2026-12-07\n";

    public function test_a_whole_dump_passes(): void
    {
        $sandbox = "/*M!999999\\- enable the sandbox mode */ \n";
        Dump::check($this->file(self::GOOD), 'dump', ['wp_options'], true);
        Dump::check($this->file($sandbox.self::GOOD), 'dump', ['wp_options'], true);

        $out = tmpfile();
        Dump::append($out, $this->file($sandbox.self::GOOD));
        $gtid = str_replace('CREATE', "SET @@GLOBAL.GTID_PURGED=/*!80000 '+'*/ 'a:1-3,\nb:1-2';\nCREATE", self::GOOD);
        Dump::check($this->file($gtid), 'dump', ['wp_options'], true);
        Dump::append($out, $this->file($gtid));
        rewind($out);
        $this->assertSame(self::GOOD."\n".self::GOOD."\n", stream_get_contents($out));
    }

    public static function badDumps(): array
    {
        return [
            'empty' => ['', 'does not start'],
            'notice first' => ["PHP Notice: x\n".self::GOOD, 'does not start'],
            'cut' => [substr(self::GOOD, 0, -32), 'cut off'],
            'use' => [str_replace('INSERT', "USE `mysql`;\nINSERT", self::GOOD), 'outside its own database'],
            'create database' => [str_replace('INSERT', "CREATE DATABASE /*!32312 IF NOT EXISTS*/ `x`;\nINSERT", self::GOOD), 'outside its own database'],
            'drop database' => [str_replace('INSERT', "/*!40000 DROP DATABASE IF EXISTS `x`*/;\nINSERT", self::GOOD), 'outside its own database'],
            'global' => [str_replace('INSERT', "SET @@GLOBAL.read_only=0;\nINSERT", self::GOOD), 'outside its own database'],
            'indented gtid' => [str_replace('INSERT', " set @@global.gtid_purged='x';\nINSERT", self::GOOD), 'outside its own database'],
            'missing table' => [str_replace('wp_options', 'wp_x', self::GOOD), 'missing: wp_options'],
        ];
    }

    #[DataProvider('badDumps')]
    public function test_a_bad_dump_is_rejected(string $content, string $message): void
    {
        $this->expectExceptionMessage($message);
        Dump::check($this->file($content), 'dump', ['wp_options'], true);
    }

    public function test_a_structure_dump_with_rows_is_rejected(): void
    {
        $this->expectExceptionMessage('holds rows');
        Dump::check($this->file(self::GOOD), 'dump', ['wp_options'], true, false);
    }

    public function test_url_pairs(): void
    {
        $pairs = Urls::pairs('https://www.eooc.org', 'https://eooc.test');
        $this->assertSame('https://eooc.test', $pairs['http://eooc.org']);
        $this->assertSame('https:\/\/eooc.test', $pairs['https:\/\/www.eooc.org']);
        $this->assertSame('https%3A%2F%2Feooc.test', $pairs['https%3A%2F%2Feooc.org']);
        $this->assertSame('//eooc.test', $pairs['//eooc.org']);
        $this->assertCount(16, $pairs);

        $this->expectExceptionMessage('contains the production address');
        Urls::pairs('https://eooc.org', 'http://eooc.org.test');
    }

    public function test_the_shell_passes_arguments_as_they_are(): void
    {
        $result = (new Shell)->run(['printf', '%s|', 'a b', '$(id)', ';x', '--', '-d']);
        $this->assertSame('a b|$(id)|;x|--|-d|', $result['out']);
        $this->assertSame(3, (new Shell)->run(['sh', '-c', 'exit 3'])['code']);
    }
}

/** @param list<string> $files */
function tap_file(array &$files, string $content): string
{
    file_put_contents($files[] = $file = tempnam(sys_get_temp_dir(), 'mwpsu'), $content);

    return $file;
}
