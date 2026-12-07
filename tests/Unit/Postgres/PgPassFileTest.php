<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\PgPassFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PgPassFileTest extends TestCase
{
    public function test_writes_one_escaped_line_with_mode_0600(): void
    {
        $file = PgPassFile::create('a:b\\c d\'"é');

        $this->assertSame("*:*:*:*:a\\:b\\\\c d'\"é\n", file_get_contents($file->path()));
        $this->assertSame(0600, fileperms($file->path()) & 0777);
    }

    public function test_empty_password_gives_an_empty_file(): void
    {
        $file = PgPassFile::create('');
        $this->assertFileExists($file->path());
        $this->assertSame(0, filesize($file->path()));
    }

    #[DataProvider('unusable')]
    public function test_refuses_line_breaks_and_nul_without_showing_the_password(string $password): void
    {
        try {
            PgPassFile::create($password);
            $this->fail('accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringNotContainsString('sentinel', $e->getMessage());
            foreach (array_slice($e->getTrace(), 0, 2) as $frame) {
                $this->assertNotContains($password, $frame['args'] ?? []);
            }
        }
    }

    public static function unusable(): array
    {
        return [["sentinel\n"], ["sentinel\r"], ["sentinel\0x"]];
    }

    public function test_remove_is_idempotent_and_leaves_a_reused_path_alone(): void
    {
        $file = PgPassFile::create('x');
        $file->remove();
        $this->assertFileDoesNotExist($file->path());

        file_put_contents($file->path(), 'someone else');
        $path = $file->path();
        $file->remove();
        unset($file);
        $this->assertFileExists($path);
        unlink($path);
    }

    public function test_is_removed_when_the_object_goes_away(): void
    {
        $file = PgPassFile::create('x');
        $path = $file->path();
        unset($file);

        $this->assertFileDoesNotExist($path);
    }
}
