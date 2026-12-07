<?php

namespace Mox3\WpSync\Tests;

use Mox3\WpSync\Tests\Support\WpSyncTestCase;

require_once __DIR__.'/Support/Harness.php';
require_once __DIR__.'/Support/WpSyncTestCase.php';

final class HarnessTest extends WpSyncTestCase
{
    public function test_the_server_is_the_throwaway_one(): void
    {
        $this->assertSame($this->h->dir.'/data/', $this->h->column('', 'SELECT @@datadir')[0]);
        $this->assertSame('1', $this->h->column('', 'SELECT @@skip_networking')[0]);
    }

    public function test_import_from_stdin_loads_a_dump_and_fails_on_bad_sql(): void
    {
        $good = "{$this->h->dir}/good.sql";
        file_put_contents($good, "CREATE TABLE t_good (id INT);\n");
        $wp = ["{$this->h->dir}/bin/wp", "--path={$this->h->localPath()}", 'db', 'import', '-'];
        $this->assertWorks($this->h->spawn($wp, [], $good));
        $this->assertContains('t_good', $this->h->column('site_local', 'SHOW TABLES'));

        file_put_contents($good, "CREATE TABLE t_bad (id INT);\nNOT SQL;\n");
        $this->assertNotSame(0, $this->h->spawn($wp, [], $good)['code']);

        // A dump cannot run programs on this Mac through the mysql client.
        file_put_contents($good, "SELECT 1;\n\\! touch {$this->h->dir}/owned\nsystem touch {$this->h->dir}/owned\n");
        $this->h->spawn($wp, [], $good);
        $this->assertFileDoesNotExist("{$this->h->dir}/owned");
    }

    /**
     * Why Remote::probe() is SQL: loading WordPress, as `wp eval-file` does, writes
     * to a production database whose WP-Cron is on.
     */
    public function test_loading_wordpress_remotely_would_write_and_a_query_does_not(): void
    {
        $path = $this->h->remotePath();
        $this->h->remoteSql("DELETE FROM wp_options WHERE option_name LIKE '%doing_cron%'");
        $count = "SELECT COUNT(*) FROM wp_options WHERE option_name='_transient_doing_cron'";

        $this->h->wp(['db', 'query', 'SELECT 1'], $path);
        $this->assertSame('0', $this->h->column('site_remote', $count)[0]);

        $this->h->wp(['eval', 'wp_schedule_single_event(time()-60, "x"); '], $path);
        $this->h->wp(['eval', '1;', '--skip-plugins', '--skip-themes'], $path);
        $this->assertSame('1', $this->h->column('site_remote', $count)[0]);
    }
}
