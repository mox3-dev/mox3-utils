<?php

namespace Mox3\WpSync\Tests;

use Mox3\WpSync\Tests\Support\Harness;
use Mox3\WpSync\Tests\Support\WpSyncTestCase;

require_once __DIR__.'/Support/Harness.php';
require_once __DIR__.'/Support/WpSyncTestCase.php';

final class SafetyTest extends WpSyncTestCase
{
    /** Reports what gets out, by web (?mox3test) or by `wp eval`. */
    private function report(): string
    {
        $port = $this->h->port;

        return <<<PHP
            function mox3_report() {
                // An outside name that this curl handle resolves to our own web server.
                \$c = curl_init('http://outside.invalid:{$port}/license.txt');
                curl_setopt_array(\$c, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2, CURLOPT_RESOLVE => ['outside.invalid:{$port}:127.0.0.1']]);
                \$curl = curl_exec(\$c);
                \$l = curl_init('http://127.0.0.1:{$port}/license.txt');
                curl_setopt_array(\$l, [CURLOPT_RETURNTRANSFER => 1, CURLOPT_TIMEOUT => 2]);
                \$http = wp_remote_post('https://www.googleapis.com.invalid/calendar/v3/calendars/x/events', ['timeout' => 2, 'headers' => ['Authorization' => 'Bearer x'], 'body' => '{}']);
                wp_schedule_single_event(time() - 60, 'mox3_test_job');
                \$mail = wp_mail('someone@prod.invalid', 'Hello', 'body text');
                return json_encode([
                    'mail' => \$mail,
                    'pre' => apply_filters('pre_wp_mail', null, ['subject' => 'x']),
                    'http' => is_wp_error(\$http) ? \$http->get_error_code() : 'sent',
                    'curl' => is_string(\$curl) && str_contains(\$curl, 'WordPress'),
                    'curl_local' => function_exists('curl_exec') && PHP_SAPI === 'cli' ? str_contains((string) curl_exec(\$l), 'WordPress') : null,
                    'cron' => count(wp_get_ready_cron_jobs()),
                    'as' => apply_filters('action_scheduler_queue_runner_concurrent_batches', 1),
                    'env' => getenv('https_proxy'),
                    'loaded' => defined('MOX3_SAFETY'),
                    'mail_fn' => basename((new ReflectionFunction('wp_mail'))->getFileName()),
                ]);
            }
            // php -S has one worker, so by web the curl probe proves something only through getenv().
            add_action('init', function () { if (isset(\$_GET['mox3test'])) { echo 'REPORT'.mox3_report(); exit; } });
            add_action('mox3_test_job', function () { touch('{$this->h->dir}/flags/job-ran'); });
            if (defined('WP_CLI')) { WP_CLI::add_command('action-scheduler run', function () { touch('{$this->h->dir}/flags/as-ran'); }); }
            PHP;
    }

    /** @return array<string, array<string, mixed>> */
    private function reports(): array
    {
        $this->h->muPlugin($this->report());
        $cli = $this->h->wp(['eval', 'echo "REPORT".mox3_report();']);
        $web = $this->h->get_('/?mox3test=1');

        return array_map(
            function (string $text): array {
                $this->assertStringContainsString('REPORT', $text);

                return json_decode(explode('REPORT', $text)[1], true);
            },
            ['cli' => $cli['out'], 'web' => $web['body']]
        );
    }

    public function test_everything_is_blocked_by_web_and_cli(): void
    {
        foreach ($this->reports() as $side => $report) {
            $this->assertFalse($report['mail'], $side);
            $this->assertFalse($report['pre'], $side);
            $this->assertSame('mox3_blocked', $report['http'], $side);
            $this->assertFalse($report['curl'], $side);
            $this->assertSame(0, $report['cron'], $side);
            $this->assertSame(0, $report['as'], $side);
            $this->assertSame('safety.php', $report['mail_fn'], $side);
        }
        $this->assertSame('', file_get_contents("{$this->h->dir}/mail.log"));
        $this->assertTrue($this->reports()['cli']['curl_local'], 'local addresses still work');
    }

    /** The same probes with the block off: proof that the tests above can fail. */
    public function test_without_it_mail_curl_and_cron_do_get_out(): void
    {
        $this->h->localConfig([], 'local', false);
        $cli = $this->reports()['cli'];

        $this->assertTrue($cli['mail']);
        $this->assertTrue($cli['curl']);
        $this->assertGreaterThan(0, $cli['cron']);
        $this->assertStringContainsString('body text', (string) file_get_contents("{$this->h->dir}/mail.log"));
    }

    public function test_wp_cron_and_the_run_commands_do_nothing(): void
    {
        $this->h->muPlugin($this->report());
        $this->h->wp(['eval', 'wp_schedule_single_event(time() - 60, "mox3_test_job");']);
        $this->h->get_('/wp-cron.php');
        $this->h->get_('/');
        $this->assertFails($this->h->wp(['cron', 'event', 'run', '--due-now']), 'blocked on a local copy');
        $this->assertFails($this->h->wp(['cron', 'event', 'run', 'mox3_test_job']), 'blocked on a local copy');
        $this->assertFails($this->h->wp(['action-scheduler', 'run', '--force']), 'blocked on a local copy');
        $this->assertFileDoesNotExist("{$this->h->dir}/flags/job-ran");
        $this->assertFileDoesNotExist("{$this->h->dir}/flags/as-ran");
    }

    public static function notLocal(): array
    {
        return ['unset' => [''], 'production' => ['production'], 'staging' => ['staging'], 'development' => ['development']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notLocal')]
    public function test_it_does_nothing_unless_local(string $type): void
    {
        $this->h->localConfig([], $type);
        foreach ($this->reports() as $side => $report) {
            $this->assertFalse($report['loaded'], $side);
            $this->assertNull($report['pre'], $side);
            $this->assertSame('pluggable.php', $report['mail_fn'], $side);
            $this->assertSame(1, $report['as'], $side);
            $this->assertFalse($report['env'], $side);
        }
        $this->assertStringNotContainsStringIgnoringCase('x-mox3', $this->h->get_('/')['headers']);
        $this->assertStringNotContainsString('prod.invalid', $this->h->get_('/wp-content/uploads/a.jpg')['headers']);
    }

    public function test_web_requests_carry_the_header(): void
    {
        $this->assertStringContainsString('X-Mox3-Safety: '.hash('sha256', "localhost:{$this->h->socket}|site_local"), $this->h->get_('/')['headers']);
    }

    public function test_a_missing_upload_goes_to_production(): void
    {
        $r = $this->h->get_('/wp-content/uploads/2026/01/a%20b.jpg?x=1');
        $this->assertSame(302, $r['status']);
        $this->assertStringContainsString('Location: '.Harness::REMOTE_URL."/wp-content/uploads/2026/01/a%20b.jpg\r\n", $r['headers']);

        @mkdir("{$this->h->localPath()}/wp-content/uploads", 0755, true);
        file_put_contents("{$this->h->localPath()}/wp-content/uploads/here.txt", 'here');
        $this->assertSame('here', $this->h->get_('/wp-content/uploads/here.txt')['body']);
        foreach (['/wp-content/uploads/x.php', '/wp-content/uploads/x.php/y.jpg', '/wp-content/uploads/x.PHTML', '/wp-content/plugins/x.jpg', '/wp-content/uploads/..%2f..%2fx.jpg'] as $path) {
            $this->assertNotSame(302, $this->h->get_($path)['status'], $path);
        }
    }

    /** Valet runs every site in one PHP-FPM pool: the proxy must not stick to the next request. */
    public function test_php_fpm_forgets_the_proxy_between_requests(): void
    {
        $fpm = dirname(PHP_BINARY, 2).'/sbin/php-fpm';
        if (! is_executable($fpm)) {
            $this->markTestSkipped('no php-fpm');
        }
        $d = $this->h->dir;
        file_put_contents("{$d}/fpm.conf", "[global]\nerror_log={$d}/fpm.log\ndaemonize=no\n[www]\nlisten={$d}/f\npm=static\npm.max_children=1\n");
        // Like wp-config.php on one site, and an unrelated site.
        file_put_contents("{$d}/with.php", "<?php define('WP_ENVIRONMENT_TYPE','local'); require '".dirname(__DIR__)."/safety.php'; echo 'P'.getmypid().'='.getenv('https_proxy').'.';");
        file_put_contents("{$d}/without.php", "<?php echo 'P'.getmypid().'='.getenv('https_proxy').getenv('no_proxy').(\$_SERVER['https_proxy'] ?? '').'.';");
        $process = proc_open([$fpm, '-n', '-F', '-y', "{$d}/fpm.conf"], [['file', '/dev/null', 'r'], ['file', "{$d}/fpm.out", 'w'], ['file', "{$d}/fpm.out", 'a']], $pipes, $d, ['PATH' => getenv('PATH')]);
        try {
            for ($i = 0; $i < 100 && ! file_exists("{$d}/f"); $i++) {
                usleep(50000);
            }
            $with = self::fastcgi("{$d}/f", "{$d}/with.php");
            $without = self::fastcgi("{$d}/f", "{$d}/without.php");
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
        $this->assertMatchesRegularExpression('#P(\d+)=http://127\.0\.0\.1:9\.#', $with);
        preg_match('/P\d+/', $with, $pid);
        $this->assertStringContainsString("{$pid[0]}=.", $without, 'same worker, no proxy');
    }

    private static function fastcgi(string $socket, string $script): string
    {
        $pair = static fn (string $k, string $v): string => chr(strlen($k)).chr(strlen($v)).$k.$v;
        $params = $pair('SCRIPT_FILENAME', $script).$pair('REQUEST_METHOD', 'GET').$pair('REQUEST_URI', '/').$pair('SERVER_PROTOCOL', 'HTTP/1.1');
        $record = static fn (int $type, string $body): string => pack('CCnnCC', 1, $type, 1, strlen($body), 0, 0).$body;
        $s = stream_socket_client("unix://{$socket}");
        fwrite($s, $record(1, pack('nCx5', 1, 0)).$record(4, $params).$record(4, '').$record(5, ''));

        return (string) stream_get_contents($s);
    }
}
