<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\DumpFile;
use Mox3\Utils\DbSync\Postgres\Interrupted;
use Mox3\Utils\DbSync\Postgres\PgRunner;
use PHPUnit\Framework\TestCase;

class DumpFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mox3dumpfile_'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach ([...(glob($this->dir.'/*') ?: []), $this->dir] as $path) {
            is_dir($path) && ! is_link($path) ? rmdir($path) : @unlink($path);
        }
    }

    public function test_creates_the_directory_and_a_private_file_under_a_loose_umask(): void
    {
        $umask = umask(0);
        try {
            $file = DumpFile::create($this->dir.'/nested', 'app_db', '_local');
            $this->assertSame(0, umask());
        } finally {
            umask($umask);
        }

        $this->assertMatchesRegularExpression('#/nested/app_db_local_\d{4}-\d\d-\d\d_\d{6}\.dump$#', $file);
        $this->assertSame('', file_get_contents($file));
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(0755, fileperms(dirname($file)) & 0777);
    }

    public function test_never_reuses_a_file(): void
    {
        $files = array_map(fn (): string => DumpFile::create($this->dir, 'app'), range(1, 5));

        $this->assertCount(5, array_unique($files));
    }

    public function test_a_database_name_cannot_leave_the_directory(): void
    {
        foreach (['../../etc/x', '/abs', '..', '', '--', "a b\n\"c"] as $name) {
            $file = DumpFile::create($this->dir, $name);
            $this->assertSame($this->dir, dirname($file));
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_][A-Za-z0-9_-]*\.dump$/', basename($file));
        }
    }

    public function test_a_directory_that_cannot_be_made_is_an_error(): void
    {
        touch($this->dir);

        $this->expectExceptionMessage('Could not create the dump directory');
        DumpFile::create($this->dir.'/sub', 'app');
    }

    public function test_verify_refuses_an_empty_or_missing_file_without_running_anything(): void
    {
        $file = DumpFile::create($this->dir, 'app');
        $this->assertVerifyFails('empty or missing', '/nonexistent', $file);
        unlink($file);
        $this->assertVerifyFails('empty or missing', '/nonexistent', $file);
    }

    public function test_verify_follows_the_exit_code(): void
    {
        $file = DumpFile::create($this->dir, 'app');
        file_put_contents($file, 'data');

        $this->assertVerifyFails('damaged or incomplete', '/usr/bin/false', $file);
        DumpFile::verify(new PgRunner, '/usr/bin/true', $file);
    }

    public function test_verify_lets_an_interrupt_through(): void
    {
        $file = DumpFile::create($this->dir, 'app');
        file_put_contents($file, 'data');
        $runner = new PgRunner;
        $runner->interrupt();

        $this->expectException(Interrupted::class);
        DumpFile::verify($runner, '/usr/bin/true', $file);
    }

    private function assertVerifyFails(string $message, string $bin, string $file): void
    {
        try {
            DumpFile::verify(new PgRunner, $bin, $file);
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return;
        }
        $this->fail('verify() accepted the file.');
    }
}
