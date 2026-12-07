<?php

namespace Mox3\Utils\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Mox3\Utils\Mox3UtilsServiceProvider;
use Mox3\Utils\Tests\Support\SshShim;
use Orchestra\Testbench\TestCase;

/** ssh-access dumps, run end to end against a fake ssh. No database is contacted. */
class SyncProductionSshTest extends TestCase
{
    private const PASSWORD = 'Zq9-uNiqUe"pw\\value';

    private SshShim $shim;

    protected function setUp(): void
    {
        $this->shim = new SshShim;
        parent::setUp();
        $this->app->useStoragePath($this->shim->dir.'/storage');
        $this->shim->env('PRODUCTION_ACCESS', 'ssh');
        $this->shim->env('PRODUCTION_SSH', 'forge@prod.invalid');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->shim->restore();
    }

    protected function getPackageProviders($app): array
    {
        return [Mox3UtilsServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.connections.production', [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1,
            'username' => 'u', 'password' => self::PASSWORD, 'database' => 'prod_app',
        ]);
    }

    private function dumped(): string
    {
        $files = glob($this->shim->dir.'/storage/app/exports/*.sql.gz');
        $this->assertCount(1, $files);

        // gunzip, not PHP: it reads every member of an appended gzip.
        return (string) shell_exec('gunzip < '.escapeshellarg($files[0]));
    }

    private function assertPasswordNotInProcessList(): void
    {
        $ps = $this->shim->log('ps');
        // The listing really covers this run's processes.
        $this->assertStringContainsString('forge@prod.invalid', $ps);

        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], self::PASSWORD);
        $optionFile = "[client]\nuser=\"u\"\npassword=\"{$escaped}\"\n";
        foreach ([self::PASSWORD, $escaped, $optionFile] as $secret) {
            $this->assertFalse(str_contains($ps, $secret), 'password found in the process list');
            // Base64 of the same bytes at each of the three alignments.
            foreach (['', 'x', 'xx'] as $pad) {
                $encoded = substr(base64_encode($pad.$secret), $pad === '' ? 0 : 4, -4);
                $this->assertFalse(str_contains($ps, $encoded), 'base64 password found in the process list');
            }
        }
        // The credentials did arrive, so absence above is not because nothing was sent.
        if ($this->shim->log('cnf') !== '') {
            $this->assertSame($optionFile, $this->shim->log('cnf'));
        }
    }

    public function test_full_dump_keeps_the_password_out_of_the_process_list(): void
    {
        $this->artisan('db:sync-production', ['--dump-only' => true])->assertExitCode(0);

        $this->assertPasswordNotInProcessList();
        $this->assertNotSame('', $this->shim->log('cnf'));
        $this->assertSame("INSERT row 1\nINSERT row 2\nINSERT row 3\n", $this->dumped());
        // Nothing read the rest of the script, so the cleanup ran.
        $this->assertSame('', $this->shim->log('stolen'));
        $this->assertFileDoesNotExist(trim($this->shim->log('cnfpath')));
    }

    public function test_trimmed_dump_keeps_the_password_out_of_the_process_list_in_every_pass(): void
    {
        // baseTables parses whole lines, so feed it the table name alone.
        file_put_contents($this->shim->dir.'/bin/mysql', str_replace(
            "printf", 'case "$*" in *information_schema.tables*) echo audit; exit 0;; esac; printf',
            file_get_contents($this->shim->dir.'/bin/mysql')
        ));

        $this->artisan('db:sync-production', [
            '--dump-only' => true, '--trim-logs' => true, '--trim-table' => ['audit:created_at'],
        ])->assertExitCode(0);

        $this->assertSame(4, substr_count($this->shim->log('ssh'), 'bash -s'), 'two queries, main pass, one append');
        $this->assertPasswordNotInProcessList();
        $this->assertStringContainsString('--ignore-table=prod_app.audit', $this->shim->log('mysqldump'));
        $this->assertStringContainsString('--where=`created_at`', $this->shim->log('mysqldump'));
        $this->assertSame(str_repeat("INSERT row 1\nINSERT row 2\nINSERT row 3\n", 2), $this->dumped());
        $this->assertSame('', $this->shim->log('stolen'));
    }

    public function test_large_dump_streams_whole(): void
    {
        $this->shim->env('SHIM_ROWS', '400000');
        $this->artisan('db:sync-production', ['--dump-only' => true])->assertExitCode(0);

        $sql = $this->dumped();
        $this->assertSame(400000, substr_count($sql, "\n"));
        $this->assertStringEndsWith("INSERT row 400000\n", $sql);
    }

    public function test_remote_dump_failure_keeps_its_exit_code_through_the_gzip_pipe(): void
    {
        $this->shim->env('SHIM_DUMP_EXIT', '7');
        $this->assertSame(1, Artisan::call('db:sync-production', ['--dump-only' => true]));
        $this->assertStringContainsString('dump failed (exit 7)', Artisan::output());
        $this->assertFileDoesNotExist(trim($this->shim->log('cnfpath')));
    }

    public function test_ssh_that_dies_without_reading_its_stdin_reports_its_exit_code(): void
    {
        $this->shim->env('SHIM_SSH_EXIT', '255');
        // Larger than a pipe buffer, so the write meets a closed pipe.
        $this->app['config']->set('database.connections.production.password', str_repeat('p', 300000));

        $this->assertSame(1, Artisan::call('db:sync-production', ['--dump-only' => true]));
        $this->assertStringContainsString('dump failed (exit 255)', Artisan::output());
    }
}
