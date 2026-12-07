<?php

namespace Mox3\Utils\Tests\Unit\Postgres;

use Mox3\Utils\DbSync\AccessSettings;
use Mox3\Utils\DbSync\Postgres\PgBinaries;
use Mox3\Utils\DbSync\Postgres\PgRunner;
use Mox3\Utils\DbSync\Postgres\SourceClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Dumps with stand-ins for ssh and pg_dump: no server. */
class SourceClientDumpTest extends TestCase
{
    private string $dir;

    private string $path;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/mox3dump_'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0700);
        $this->path = (string) getenv('PATH');
        putenv("PATH={$this->dir}:{$this->path}");
    }

    protected function tearDown(): void
    {
        putenv("PATH={$this->path}");
        array_map('unlink', glob($this->dir.'/*') ?: []);
        rmdir($this->dir);
    }

    public function test_ssh_output_reaches_the_file_byte_for_byte(): void
    {
        $bytes = random_bytes(3_000_000);
        file_put_contents($this->dir.'/bytes', $bytes);
        $this->script('ssh', 'cat >/dev/null; echo "pg_dump: warning: noise" >&2; cat '.escapeshellarg($this->dir.'/bytes'));

        $umask = umask(0);
        try {
            $this->client('ssh')->dump($this->dir.'/out', false, 'unused');
        } finally {
            umask($umask);
        }

        $this->assertTrue(file_get_contents($this->dir.'/out') === $bytes);
        $this->assertSame(0600, fileperms($this->dir.'/out') & 0777);
    }

    public function test_a_failure_deletes_the_file_and_shows_only_stderr(): void
    {
        foreach (['ssh', 'direct'] as $access) {
            $bin = $this->script($access === 'ssh' ? 'ssh' : 'pg_dump', 'echo ROWDATA; echo went wrong >&2; exit 1');
            touch($this->dir.'/out');
            try {
                $this->client($access)->dump($this->dir.'/out', false, $bin);
                $this->fail('No error.');
            } catch (\RuntimeException $e) {
                $this->assertSame('went wrong', $e->getMessage());
            }
            $this->assertFileDoesNotExist($this->dir.'/out');
        }
    }

    public function test_a_file_with_contents_is_neither_overwritten_nor_deleted(): void
    {
        file_put_contents($this->dir.'/out', 'precious');

        try {
            $this->client('direct')->dump($this->dir.'/out', false, $this->script('pg_dump', 'exit 0'));
            $this->fail('No error.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to overwrite', $e->getMessage());
        }
        $this->assertSame('precious', file_get_contents($this->dir.'/out'));
    }

    /** A file size limit stands in for a full disk: the write comes back short, then fails. */
    public function test_a_full_disk_fails_and_deletes_the_file(): void
    {
        $this->script('ssh', 'cat >/dev/null; head -c 3000000 /dev/zero');
        $code = sprintf(
            'require %s; $a = new %s("ssh", "127.0.0.1", 1, "u", "p", "d", "host"); $r = new %s;'
            .'set_error_handler(function ($n, $m) { if (error_reporting() & $n) { throw new ErrorException($m); } });'
            .'try { (new %s($a, new %s("/nonexistent", $r), $r))->dump(%s, false, "unused"); echo "no error"; }'
            .'catch (Throwable $e) { echo $e->getMessage(); }',
            var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true),
            '\\'.AccessSettings::class, '\\'.PgRunner::class, '\\'.SourceClient::class, '\\'.PgBinaries::class,
            var_export($this->dir.'/out', true),
        );
        $process = new Process(['bash', '-c', 'trap "" XFSZ; ulimit -f 1000; exec "$0" -r "$1"', PHP_BINARY, $code]);
        $process->run();

        $this->assertStringContainsString('Is the disk full?', $process->getOutput(), $process->getErrorOutput());
        $this->assertFileDoesNotExist($this->dir.'/out');
    }

    private function client(string $access): SourceClient
    {
        $runner = new PgRunner;

        return new SourceClient(
            new AccessSettings($access, '127.0.0.1', 1, 'user', 'password', 'db', 'host'),
            new PgBinaries('/nonexistent', $runner),
            $runner,
        );
    }

    private function script(string $name, string $body): string
    {
        file_put_contents("{$this->dir}/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$this->dir}/{$name}", 0700);

        return "{$this->dir}/{$name}";
    }
}
