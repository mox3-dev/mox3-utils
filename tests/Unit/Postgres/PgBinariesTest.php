<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\Postgres\PgBinaries;
use Mox3\Utils\DbSync\Postgres\PgRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PgBinariesTest extends TestCase
{
    private string $root;

    private string $savedPath;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/mox3bin_'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->savedPath = (string) getenv('PATH');
        putenv('PATH=/usr/bin-none');
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->savedPath);
        foreach (glob($this->root.'/*/*') ?: [] as $file) {
            unlink($file);
        }
        array_map('rmdir', glob($this->root.'/*') ?: []);
        rmdir($this->root);
    }

    public function test_explicit_bin_dir_is_the_only_place_searched(): void
    {
        $other = $this->install('other', '18.1');
        $own = $this->install('own', '16.2');
        putenv("PATH={$other}");
        $binaries = $this->binaries($own.'/', [$other]);

        $this->assertSame("{$own}/psql", $binaries->any('psql'));
        $this->assertSame($own, $binaries->forMajor(16)?->dir);
        $this->assertNull($binaries->forMajor(18));
    }

    public function test_missing_client_in_bin_dir_names_the_dir(): void
    {
        $this->expectExceptionMessage("No working psql in mox3-utils.postgres.bin_dir [{$this->root}/nope]");

        $this->binaries($this->root.'/nope')->any('psql');
    }

    public function test_missing_client_without_bin_dir_says_how_to_fix_it(): void
    {
        $this->expectExceptionMessage('set mox3-utils.postgres.bin_dir');

        $this->binaries('')->any('psql');
    }

    public function test_path_comes_before_install_dirs(): void
    {
        $path = $this->install('path', '17.0');
        $this->install('pg@18', '18.0');
        putenv("PATH={$path}:relative:");
        $binaries = $this->binaries(null, [$this->root.'/pg@*']);

        $this->assertSame("{$path}/psql", $binaries->any('psql'));
        $this->assertSame("{$this->root}/pg@18/pg_dump", $binaries->forMajor(18)?->pgDump());
    }

    public function test_at_least_takes_the_lowest_that_qualifies(): void
    {
        foreach (['18', '16', '15', '9'] as $major) {
            $this->install("pg@{$major}", "{$major}.3");
        }
        $binaries = $this->binaries(null, [$this->root.'/pg@*']);

        $this->assertSame(16, $binaries->atLeast(16)?->major);
        $this->assertSame(18, $binaries->atLeast(17)?->major);
        $this->assertNull($binaries->atLeast(19));
        $this->assertNull($binaries->forMajor(17));
    }

    public function test_a_set_needs_all_three_clients_at_one_version(): void
    {
        $partial = $this->install('partial', '18.0');
        unlink("{$partial}/pg_restore");
        $mixed = $this->install('mixed', '18.0');
        $this->script("{$mixed}/pg_dump", 'pg_dump', '17.0');
        putenv("PATH={$partial}:{$mixed}");
        $binaries = $this->binaries(null);

        $this->assertSame([], $binaries->sets());
        $this->assertSame("{$partial}/psql", $binaries->any('psql'));
    }

    public function test_a_broken_client_is_skipped(): void
    {
        $broken = $this->install('broken', '18.0');
        file_put_contents("{$broken}/psql", "#!/bin/sh\necho 'dyld: missing library' >&2\nexit 134\n");
        $good = $this->install('good', '18.0');
        putenv("PATH={$broken}:{$good}");

        $this->assertSame("{$good}/psql", $this->binaries(null)->any('psql'));
        $this->assertSame($good, $this->binaries(null)->forMajor(18)?->dir);
    }

    public function test_debian_wrapper_is_skipped(): void
    {
        $dir = $this->install('usrbin', '18.0');
        rename("{$dir}/psql", "{$dir}/pg_wrapper");
        symlink("{$dir}/pg_wrapper", "{$dir}/psql");
        putenv("PATH={$dir}");

        $this->assertSame([], $this->binaries(null)->sets());
    }

    public function test_versions_are_read_once(): void
    {
        $dir = $this->install('counted', '18.0');
        $log = "{$dir}/log";
        file_put_contents("{$dir}/psql", "#!/bin/sh\necho x >> '{$log}'\necho 'psql (PostgreSQL) 18.0'\n");
        $binaries = $this->binaries($dir);

        $binaries->any('psql');
        $binaries->forMajor(18);
        $binaries->atLeast(14);

        $this->assertSame("x\n", file_get_contents($log));
    }

    #[DataProvider('versions')]
    public function test_parse_major(string $output, ?int $major): void
    {
        $this->assertSame($major, PgBinaries::parseMajor($output));
    }

    public static function versions(): array
    {
        return [
            ['pg_dump (PostgreSQL) 18.7 (Homebrew)', 18],
            ['psql (PostgreSQL) 16.4 (Ubuntu 16.4-1.pgdg22.04+1)', 16],
            ['psql (PostgreSQL) 19beta1', 19],
            ['psql (PostgreSQL) 9.6.24', 9],
            ['mysql  Ver 8.4', null],
            ['', null],
        ];
    }

    private function binaries(?string $binDir, array $installDirs = []): PgBinaries
    {
        return new PgBinaries($binDir, new PgRunner, $installDirs);
    }

    private function install(string $name, string $version): string
    {
        $dir = "{$this->root}/{$name}";
        mkdir($dir);
        foreach (['psql', 'pg_dump', 'pg_restore'] as $binary) {
            $this->script("{$dir}/{$binary}", $binary, $version);
        }

        return $dir;
    }

    private function script(string $path, string $binary, string $version): void
    {
        file_put_contents($path, "#!/bin/sh\necho '{$binary} (PostgreSQL) {$version}'\n");
        chmod($path, 0700);
    }
}
