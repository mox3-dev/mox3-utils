<?php

namespace Mox3\WpSync\Tests;

use Mox3\WpSync\Tests\Support\Harness;
use Mox3\WpSync\Tests\Support\WpSyncTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__.'/Support/Harness.php';
require_once __DIR__.'/Support/WpSyncTestCase.php';

final class PullTest extends WpSyncTestCase
{
    private string $before = '';

    private string $remoteBefore = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->mark();
    }

    private function mark(): void
    {
        $this->before = $this->h->checksum('site_local');
        $this->remoteBefore = $this->h->checksum('site_remote');
    }

    /** Whatever else happens, production stays as it was, transients and cron included. */
    protected function tearDown(): void
    {
        if ($this->remoteBefore !== '') {
            $this->assertSame($this->remoteBefore, $this->h->checksum('site_remote'));
            foreach ($this->h->sshLog() as $line) {
                $this->assertMatchesRegularExpression('#\Aprod cd sites/(?:prod|none|\.\.) && wp db (query --skip-column-names|export - --single-transaction( --exclude_tables=[a-z_,]+| --where=false --tables=[a-z_,]+)?)\z#', $line);
            }
        }
    }

    private function option(string $name, string $db = 'site_local'): ?string
    {
        return $this->h->column($db, "SELECT option_value FROM wp_options WHERE option_name='{$name}'")[0] ?? null;
    }

    private function assertUntouched(): void
    {
        $this->assertSame($this->before, $this->h->checksum('site_local'));
    }

    /** @return list<string> */
    private function files(string $pattern): array
    {
        return glob($this->h->stateDir()."/{$pattern}") ?: [];
    }

    // Success

    public function test_a_pull_copies_clears_and_rewrites(): void
    {
        $cron = $this->option('cron', 'site_remote');
        $this->assertNotNull($cron);
        $result = $this->h->pull();
        $this->assertWorks($result);

        $this->assertSame('Production title', $this->option('blogname'));
        $this->assertSame($this->h->localUrl, $this->option('home'));
        $this->assertNotContains('wp_only_local', $this->h->column('site_local', 'SHOW TABLES'));

        // Structure without rows.
        $this->assertSame(['0'], $this->h->column('site_local', 'SELECT COUNT(*) FROM wp_logs'));
        $this->assertStringContainsString('production has no table wp_not_there', $result['out']);

        // Serialized, escaped, encoded and scheme-less addresses.
        $links = unserialize($this->option('my_links'));
        $this->assertSame("{$this->h->localUrl}/page", $links['link']);
        $this->assertSame("{$this->h->localUrl}/x", $links['deep']['www']);
        $this->assertSame("\u{1F600} {$this->h->localUrl}", $links['deep']['emoji']);
        $post = $this->h->column('site_local', "SELECT post_content FROM wp_posts WHERE post_title='kadence'")[0];
        $bare = "127.0.0.1:{$this->h->port}";
        foreach (["\"http:\\/\\/{$bare}\\/a.jpg\"", "{$this->h->localUrl}/b", rawurlencode("{$this->h->localUrl}/c"), "//{$bare}/d", 'name@prod.invalid', 'https://app.prod.invalid/e'] as $expected) {
            $this->assertStringContainsString($expected, $post);
        }
        $this->assertSame(Harness::REMOTE_URL.'/?p=99', $this->h->column('site_local', "SELECT guid FROM wp_posts WHERE post_title='kadence'")[0]);

        // Cleared, and only what was asked.
        foreach (['secret_mailer', 'kit_one', '_transient_token'] as $gone) {
            $this->assertNull($this->option($gone), $gone);
        }
        $this->assertSame('stay', $this->option('kitten'));
        $this->assertSame('stay', $this->option('secretXmailer'));
        $this->assertNotSame($cron, $this->option('cron'));
        $meta = $this->h->column('site_local', 'SELECT meta_key FROM wp_usermeta');
        $this->assertContains('keepme', $meta);
        $this->assertEmpty(array_intersect(['session_tokens', '_application_passwords', 'wp_kit_token'], $meta));

        // Files.
        $this->assertSame([], [...$this->files('backup*'), ...$this->files('production*'), ...$this->files('*.partial')]);
        $this->assertStringContainsString('only until the import succeeds', strstr($result['out'], '[y/N]', true), 'said before the question');
        $after = substr($result['out'], strpos($result['out'], 'Backing up'));
        $this->assertStringNotContainsString('backup-', $after, 'nothing points at the deleted file');
        $this->assertStringContainsString('backup of the previous one was deleted', $after);
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->h->stateDir())), -4));
        $this->assertSame(200, $this->h->get_('/')['status']);
        $this->assertCount(3, $this->h->sshLog());
        $this->assertSame('', file_get_contents("{$this->h->dir}/mail.log"));
    }

    /** @param list<string> $days */
    private function olderBackups(array $days): void
    {
        mkdir($this->h->stateDir(), 0700, true);
        foreach ($days as $day) {
            file_put_contents($this->h->stateDir()."/backup-{$day}-000000.sql", $day);
        }
    }

    public function test_a_success_leaves_older_backups_alone(): void
    {
        $this->olderBackups(['20200101', '20200102', '20200103', '20200104']);
        $before = $this->files('*backup*');
        $this->h->localConfig(['structure_only' => []]);
        $this->h->flag('dump-sandbox');
        $this->assertWorks($this->h->pull());
        $this->assertSame($before, $this->files('*backup*'));
        $this->assertSame(['1'], $this->h->column('site_local', 'SELECT COUNT(*) FROM wp_logs'));
        $this->assertCount(2, $this->h->sshLog());
    }

    public function test_a_backup_that_cannot_be_deleted_is_only_a_warning(): void
    {
        // Locked by the Finder's flag once the new data is in.
        $this->h->muPlugin('if (get_option("kitten")) { exec("/usr/bin/chflags uchg ".escapeshellarg(glob("'.$this->h->stateDir().'/backup-*.sql")[0])); }');
        $result = $this->h->pull();
        $left = $this->files('backup-*.sql');
        Harness::exec(['/usr/bin/chflags', '-R', 'nouchg', $this->h->stateDir()]);

        $this->assertWorks($result);
        $this->assertCount(1, $left);
        $this->assertStringContainsString("Warning: could not delete the backup {$left[0]}", $result['out']);
        $this->assertSame('Production title', $this->option('blogname'));
        $this->assertSame([], $this->files('*.needed'));
    }

    /** At every step between replacing and the end of verification, the backup is there. */
    public function test_the_backup_outlives_every_step_on_the_new_data(): void
    {
        $this->h->muPlugin('if (get_option("kitten")) { file_put_contents("'.$this->h->dir.'/flags/seen", count(glob("'.$this->h->stateDir().'/backup-*.sql*")), FILE_APPEND); }');
        $this->assertWorks($this->h->pull());
        $this->assertMatchesRegularExpression('/\A2{17,}\z/', file_get_contents("{$this->h->dir}/flags/seen"), 'the file and its mark, at 16 replacements and the check');
        $this->assertSame([], $this->files('backup*'));
    }

    public function test_dump_only_keeps_the_file_and_changes_nothing(): void
    {
        $this->h->localConfig([], 'local', false, "define('DISABLE_WP_CRON', true);");
        $this->assertWorks($this->h->wp(['mox3', 'pull', '--dump-only']));
        [$file] = $this->files('*.sql');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        $sql = file_get_contents($file);
        $this->assertStringContainsString('CREATE TABLE `wp_logs`', $sql);
        $this->assertStringNotContainsString('INSERT INTO `wp_logs`', $sql);
        $this->assertStringContainsString('Production title', $sql);
        $this->assertSame([], $this->files('*.partial'));
        $this->assertUntouched();
    }

    // Refusals

    /** @return array<string, array{0: callable(Harness): void, 1: string}> */
    public static function refusals(): array
    {
        // Without the safety file the local site runs its own jobs, which write.
        $noCron = "define('DISABLE_WP_CRON', true);";
        $woo = 'CREATE TABLE wp_woocommerce_order_items (id INT)';
        $active = 'UPDATE wp_options SET option_value=\'a:1:{i:0;s:27:"woocommerce/woocommerce.php";}\' WHERE option_name=\'active_plugins\'';

        return [
            'environment unset' => [fn ($h) => $h->localConfig([], '', true, $noCron), "environment type is 'production'"],
            'environment staging' => [fn ($h) => $h->localConfig([], 'staging', true, $noCron), "environment type is 'staging'"],
            'remote database host' => [fn ($h) => $h->localConfig([], 'local', true, '', "0:{$h->socket}"), 'is not this machine'],
            'tunnel' => [fn ($h) => rename("{$h->dir}/data/auto.cnf", "{$h->dir}/data/auto.cnf.away") && file_put_contents("{$h->dir}/data/auto.cnf", "[auto]\nserver-uuid=00000000-0000-0000-0000-000000000000\n"), 'does not run on this machine'],
            'no safety file' => [fn ($h) => $h->localConfig([], 'local', false, $noCron), 'safety file is not active (loaded)'],
            'safety off for web' => [fn ($h) => $h->localConfig([], 'local', false, "{$noCron} if (PHP_SAPI === 'cli') { require '".dirname(__DIR__)."/safety.php'; }"), 'not active for web requests'],
            'web on another database' => [fn ($h) => $h->localConfig([], 'local', false, "require '".dirname(__DIR__)."/safety.php'; if (PHP_SAPI !== 'cli') { header('X-Mox3-Safety: '.hash('sha256', 'localhost|other')); }"), 'not active for web requests'],
            'mail block removed' => [fn ($h) => $h->muPlugin("remove_all_filters('pre_wp_mail');"), 'safety file is not active (email)'],
            'http block removed' => [fn ($h) => $h->muPlugin("remove_all_filters('pre_http_request');"), 'safety file is not active (http)'],
            'cron block removed' => [fn ($h) => $h->muPlugin("remove_all_filters('pre_get_ready_cron_jobs');"), 'safety file is not active (cron)'],
            'object cache' => [fn ($h) => $h->muPlugin('wp_using_ext_object_cache(true);'), 'object cache'],
            'no config' => [fn ($h) => $h->localConfig(['url' => '']), "needs 'url'"],
            'unsafe table name' => [fn ($h) => $h->localConfig(['structure_only' => ['a;b']]), 'not a plain name'],
            'unsafe option pattern' => [fn ($h) => $h->localConfig(['clear_options' => ["x' OR 1"]]), 'not a plain name'],
            'ssh option as host' => [fn ($h) => $h->localConfig(['ssh' => '-oProxyCommand=id']), 'not a plain host'],
            'wrong production address' => [fn ($h) => $h->localConfig(['url' => 'https://other.invalid']), "but MOX3_SYNC says 'https://other.invalid'"],
            'local address elsewhere' => [fn ($h) => $h->localConfig([], 'local', true, "define('WP_HOME', 'http://192.0.2.1');"), 'is not on this machine'],
            'same address' => [fn ($h) => $h->localConfig(['url' => $h->localUrl]), 'contains the production address'],
            'woocommerce tables locally' => [fn ($h) => $h->localSql($woo), 'The local site has WooCommerce'],
            'woocommerce active locally' => [fn ($h) => $h->localSql($active), 'The local site has WooCommerce'],
            'woocommerce tables on production' => [fn ($h) => $h->remoteSql($woo), 'Production has WooCommerce'],
            'woocommerce active on production' => [fn ($h) => $h->remoteSql($active), 'Production has WooCommerce'],
            'multisite locally' => [fn ($h) => $h->localSql('CREATE TABLE wp_blogs (id INT)'), 'The local site is a multisite'],
            'multisite on production' => [fn ($h) => $h->remoteSql('CREATE TABLE wp_blogs (id INT)'), 'Production is a multisite'],
            'other prefix on production' => [fn ($h) => $h->remoteSql('RENAME TABLE wp_options TO xx_options'), 'table prefix'],
            'not the site folder' => [fn ($h) => $h->localConfig(['path' => 'sites/..']), '(exit 3): ERROR: Unable to determine the document root.'],
            'no such folder' => [fn ($h) => $h->localConfig(['path' => 'sites/none']), 'Could not read production'],
            'ssh fails' => [fn ($h) => $h->flag('ssh-exit'), 'Connection refused'],
            'dump cut off' => [fn ($h) => $h->flag('dump-cut'), 'cut off'],
            'notice before the dump' => [fn ($h) => $h->flag('dump-notice'), 'does not start'],
            'local backup fails' => [fn ($h) => $h->flag('fail-mysqldump'), 'local backup failed'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_it_refuses_and_changes_nothing(callable $arrange, string $message): void
    {
        $arrange($this->h);
        $this->mark();
        try {
            $this->assertFails($this->h->pull(), $message);
            $this->assertFails($this->h->wp(['mox3', 'pull', '--replace=site_local']), $message);
        } finally {
            if (is_file("{$this->h->dir}/data/auto.cnf.away")) {
                rename("{$this->h->dir}/data/auto.cnf.away", "{$this->h->dir}/data/auto.cnf");
            }
        }
        $this->assertUntouched();
        $this->assertSame([], [...$this->files('*.sql'), ...$this->files('*.partial')]);
    }

    public function test_no_flag_skips_a_refusal_or_the_prompt(): void
    {
        foreach (['--force', '--yes', '--push', '--skip-safety'] as $flag) {
            $this->assertFails($this->h->wp(['mox3', 'pull', $flag]), 'unknown');
        }
        $this->assertFails($this->h->wp(['mox3', 'pull']), 'confirmed at a terminal');
        $this->assertFails($this->h->pull([], 'n'), 'Not confirmed');
        $this->assertFails($this->h->pull([], ''), 'Not confirmed');
        $this->assertUntouched();
        $this->assertSame([], $this->files('*.sql'));
    }

    public function test_a_second_pull_waits_its_turn(): void
    {
        mkdir($this->h->stateDir(), 0700, true);
        $lock = fopen($this->h->stateDir().'/lock', 'c');
        flock($lock, LOCK_EX);
        $this->assertFails($this->h->pull(), 'Another pull');
        $this->assertUntouched();
    }

    // --replace

    public function test_naming_the_database_replaces_it_without_a_terminal(): void
    {
        $result = $this->h->wp(['mox3', 'pull', '--replace=site_local']);
        $this->assertWorks($result);
        $this->assertSame('Production title', $this->option('blogname'));
        $this->assertSame($this->h->localUrl, $this->option('home'));
        foreach (['From:     '.Harness::REMOTE_URL, 'To:       '.$this->h->localUrl, 'Database: site_local on', 'Backup:   '] as $line) {
            $this->assertStringContainsString($line, $result['out']);
        }
        $this->assertStringNotContainsString('[y/N]', $result['out']);
        $this->assertStringContainsString('only until the import succeeds', strstr($result['out'], 'Backing up', true));
        $this->assertSame([], $this->files('backup*'));
    }

    /** @return array<string, array{0: list<string>, 1: string}> */
    public static function badReplacements(): array
    {
        return [
            'another database' => [['--replace=site_remote'], "this site's database is 'site_local'"],
            'other case' => [['--replace=SITE_LOCAL'], "this site's database is 'site_local'"],
            'longer' => [['--replace=site_local '], "this site's database is 'site_local'"],
            'a truthy word' => [['--replace=1'], "this site's database is 'site_local'"],
            'empty' => [['--replace='], 'needs the name'],
            'valueless' => [['--replace'], 'replace'],
            'negated' => [['--no-replace'], 'replace'],
            'twice' => [['--replace=site_remote', '--replace=site_local'], 'once'],
            'with dump-only' => [['--replace=site_local', '--dump-only'], 'cannot be combined'],
        ];
    }

    /** @param list<string> $args */
    #[DataProvider('badReplacements')]
    public function test_any_other_replace_changes_nothing_and_connects_to_nothing(array $args, string $message): void
    {
        foreach ([$this->h->wp(['mox3', 'pull', ...$args]), $this->h->pull($args)] as $result) {
            $this->assertFails($result, $message);
        }
        $this->assertSame([], $this->h->sshLog());
        $this->assertUntouched();
        $this->assertSame([], $this->files('*.sql'));
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function standingReplacements(): array
    {
        return [
            'user config' => ['wp-cli.yml', []],
            'project config' => ['home/wp-cli.yml', []],
            'alias' => ['wp-cli.yml', ['@mine']],
        ];
    }

    /** @param list<string> $before */
    #[DataProvider('standingReplacements')]
    public function test_wp_cli_config_cannot_make_replace_permanent(string $file, array $before): void
    {
        $file = "{$this->h->dir}/{$file}";
        $old = is_file($file) ? file_get_contents($file) : null;
        $yaml = $before ? "'@mine':\n  path: {$this->h->localPath()}\n  mox3 pull:\n    replace: site_local\n  replace: site_local\n" : "mox3 pull:\n  replace: site_local\n";
        file_put_contents($file, $old.$yaml);
        try {
            $path = $before ?: ["--path={$this->h->localPath()}"];
            $plain = $this->h->spawn(["{$this->h->dir}/bin/wp", ...$path, 'mox3', 'pull']);
            // The question cannot be answered either: --prompt reads options from stdin.
            $stdin = "{$this->h->dir}/flags/stdin";
            file_put_contents($stdin, "\nsite_local\n");
            $prompt = $this->h->spawn(["{$this->h->dir}/bin/wp", ...$path, 'mox3', 'pull', '--prompt=replace'], [], $stdin);
        } finally {
            $old === null ? unlink($file) : file_put_contents($file, $old);
        }
        // wp-cli does hand the config value to the command; an alias value it drops.
        $this->assertFails($plain, $before ? 'confirmed at a terminal' : 'only on the command line');
        $this->assertNotSame(0, $prompt['code'], $prompt['out']);
        $this->assertUntouched();
        $this->assertSame([], $this->files('backup*'));
    }

    public function test_the_no_terminal_error_names_the_option(): void
    {
        $this->assertFails($this->h->wp(['mox3', 'pull']), '--replace=site_local');
        $this->assertStringContainsString("owner's yes", $this->h->wp(['mox3', 'pull'])['err']);
        $this->assertUntouched();
    }

    /** wp-cli config and the environment can point wp at another server; a pull ignores both. */
    public function test_wp_cli_config_and_mysql_variables_cannot_redirect_it(): void
    {
        file_put_contents("{$this->h->dir}/home/wp-cli.yml", "ssh: prod\n");
        file_put_contents("{$this->h->localPath()}/wp-cli.yml", "ssh: prod\n");
        try {
            // Run as the command itself would be: past wp-cli's own ssh handling.
            $result = $this->h->pull([], 'y', ['WP_CLI_SSH_RUN' => '1', 'MYSQL_UNIX_PORT' => '/nonexistent', 'MYSQL_HOST' => 'elsewhere.invalid']);
        } finally {
            unlink("{$this->h->dir}/home/wp-cli.yml");
            unlink("{$this->h->localPath()}/wp-cli.yml");
        }
        $this->assertWorks($result);
        $this->assertCount(3, $this->h->sshLog());
    }

    /** A crashed pull can leave production's address in the local database. */
    public function test_the_first_look_at_the_local_site_calls_nobody(): void
    {
        $this->h->localConfig([], 'local', false);
        $this->h->muPlugin('wp_remote_get("http://127.0.0.1:'.$this->h->port.'/?mox3called=1"); add_action("init", function () { if (!wp_next_scheduled("x")) wp_schedule_single_event(time() - 60, "x"); }, 1); if (isset($_GET["doing_wp_cron"]) || isset($_GET["mox3called"])) { touch("'.$this->h->dir.'/flags/called"); exit; }');
        $this->mark();
        $this->assertFails($this->h->pull(), 'safety file is not active');
        $this->assertFileDoesNotExist("{$this->h->dir}/flags/called");
        $this->assertNull($this->option('_transient_doing_cron'));
    }

    // Failure after the backup

    /** @return array<string, array{0: callable(Harness): void, 1: string}> */
    public static function failures(): array
    {
        return [
            'import' => [fn ($h) => $h->flag('dump-extra', "THIS IS NOT SQL;\n"), 'The import failed'],
            'clearing' => [fn ($h) => $h->remoteSql('DROP TABLE wp_usermeta'), 'query failed'],
            'changing addresses' => [fn ($h) => $h->muPlugin('if (get_option("kitten")) { fwrite(STDERR, "broken"); exit(3); }'), 'Changing addresses failed'],
            'verification' => [fn ($h) => $h->remoteSql("CREATE TABLE wp_nokey (line TEXT); INSERT INTO wp_nokey VALUES ('".Harness::REMOTE_URL."')"), 'left in: wp_nokey.line'],
            'safety gone' => [fn ($h) => $h->muPlugin('if (get_option("kitten")) { remove_all_filters("pre_http_request"); }'), 'safety file is not active (http)'],
            'odd column name' => [fn ($h) => $h->remoteSql("CREATE TABLE wp_odd (id INT PRIMARY KEY, `a'; DROP DATABASE site_remote; --` TEXT)"), 'Unsupported column name'],
            'woocommerce slipped in' => [fn ($h) => $h->flag('dump-extra', "CREATE TABLE IF NOT EXISTS wp_woocommerce_x (id INT);\n"), 'has WooCommerce'],
        ];
    }

    #[DataProvider('failures')]
    public function test_a_failure_restores_the_local_database(callable $arrange, string $message): void
    {
        $this->failAndRestore($arrange, $message, fn () => $this->h->pull());
    }

    #[DataProvider('failures')]
    public function test_a_failure_with_replace_restores_it_too(callable $arrange, string $message): void
    {
        $this->failAndRestore($arrange, $message, fn () => $this->h->wp(['mox3', 'pull', '--replace=site_local']));
    }

    private function failAndRestore(callable $arrange, string $message, callable $run): void
    {
        $arrange($this->h);
        $this->mark();
        $result = $run();
        $this->assertFails($result, $message);
        $this->assertStringContainsString('was restored from its backup', $result['out'].$result['err']);
        $this->assertUntouched();
        $this->assertCount(1, $this->files('*.sql'), 'the backup stays');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->files('*.sql')[0])), -4));
        $this->assertSame([], $this->files('*.needed'));

        // It really is the old database.
        $wp = ["{$this->h->dir}/bin/wp", "--path={$this->h->localPath()}"];
        $this->assertWorks($this->h->spawn([...$wp, 'db', 'reset', '--yes']));
        $this->assertWorks($this->h->spawn([...$wp, 'db', 'import', '-'], [], $this->files('*.sql')[0]));
        $this->assertUntouched();
    }

    public function test_a_failure_before_replacing_keeps_the_backup(): void
    {
        // The second check fails: the safety file is gone once there is a backup.
        $this->h->muPlugin('if (glob("'.$this->h->stateDir().'/backup-*.sql")) { remove_all_filters("pre_http_request"); }');
        $this->assertFails($this->h->pull(), 'safety file is not active (http)');
        $this->assertCount(1, $this->files('backup-*.sql'));
        $this->assertSame([], $this->files('*.needed'));
        $this->assertUntouched();
    }

    public function test_failures_leave_three_backups_and_every_one_still_needed(): void
    {
        $this->olderBackups(['20200101', '20200102', '20200103', '20200104', '20990101']);
        // What a failed restore or a power cut leaves.
        touch($this->h->stateDir().'/backup-20200101-000000.sql.needed');
        file_put_contents($this->h->stateDir().'/backup-20990102-000000.sql', 'x');
        touch($this->h->stateDir().'/backup-20990102-000000.sql.needed');
        $this->h->flag('dump-extra', "THIS IS NOT SQL;\n");
        $this->assertFails($this->h->pull(), 'was restored from its backup');

        $names = array_map(fn (string $file): string => substr(basename($file), 7, 8), $this->files('backup-*.sql'));
        $today = array_splice($names, 2, 1);
        $this->assertSame(['20200101', '20200104', '20990101', '20990102'], $names);
        $this->assertMatchesRegularExpression('/\A20[2-8]\d{5}\z/', $today[0], "this run's own");
    }

    public static function signals(): array
    {
        return ['Ctrl-C' => [SIGINT], 'kill' => [SIGTERM], 'closed terminal' => [SIGHUP], 'Ctrl-backslash' => [SIGQUIT], 'exit without a catch' => [SIGUSR1]];
    }

    #[DataProvider('signals')]
    public function test_an_interrupted_import_is_restored(int $signal): void
    {
        // The server sleeps on after its client is gone: each case needs its own number.
        $seconds = 60 + $signal;
        // SIGUSR1 stands in for a fatal error: it exits mid-pull, past every catch.
        file_put_contents("{$this->h->dir}/exit.php", '<?php pcntl_signal(SIGUSR1, fn () => exit(9));');
        $this->h->flag('dump-extra', "SELECT SLEEP({$seconds});\n");
        $process = proc_open(
            ['/usr/bin/expect', '-c', 'set timeout 120; spawn -noecho '."{$this->h->dir}/bin/wp --path={$this->h->localPath()} --require={$this->h->dir}/exit.php".' mox3 pull; set f [open "'.$this->h->dir.'/flags/pid" w]; puts $f [exp_pid]; close $f; expect "y/N\] "; send "y\r"; expect eof'],
            [['file', '/dev/null', 'r'], $out = tmpfile(), $out], $pipes, "{$this->h->dir}/home", $this->h->env()
        );
        for ($i = 0; $i < 300 && ! $this->h->column('', "SELECT 1 FROM information_schema.PROCESSLIST WHERE INFO LIKE 'SELECT SLEEP({$seconds}%'"); $i++) {
            usleep(100000);
        }
        $this->assertLessThan(300, $i, 'the import never started');
        $this->h->flag('slow-mysql');
        $pid = (int) file_get_contents("{$this->h->dir}/flags/pid");
        $this->assertGreaterThan(1, $pid);
        posix_kill($pid, $signal);
        // A second one, during the restore, changes nothing, and no other pull gets in.
        usleep(1500000);
        $this->assertFalse(flock(fopen($this->h->stateDir().'/lock', 'c'), LOCK_EX | LOCK_NB), 'the restore still holds the lock');
        $this->assertGreaterThan(1, $pid);
        if ($signal !== SIGUSR1) {
            posix_kill($pid, $signal);
        }
        $start = microtime(true);
        proc_close($process);

        rewind($out);
        $text = stream_get_contents($out);
        $this->assertStringContainsString($signal === SIGUSR1 ? 'Restoring' : 'was restored from its backup', $text);
        $this->assertSame([], $this->files('production*'));
        $this->assertCount(1, $this->files('backup-*.sql'));
        $this->assertSame([], $this->files('*.needed'));
        $this->assertLessThan(30, microtime(true) - $start);
        $this->assertUntouched();
    }

    public function test_a_failed_restore_says_how_to_finish_by_hand(): void
    {
        $this->h->muPlugin('if (get_option("kitten")) { touch("'.$this->h->dir.'/flags/fail-mysql"); exit(3); }');
        $result = $this->h->pull();
        $text = str_replace(["\r", "\n"], '', $result['out']);
        $this->assertFails($result, 'THE RESTORE FAILED');
        [$backup] = $this->files('backup-*.sql');
        $this->assertStringContainsString($backup, $text);
        $this->assertFileExists("{$backup}.needed");
        $this->assertMatchesRegularExpression('/(wp --path=.* db reset --yes && wp .* db import - < \'[^\']+\')/', $result['out']);

        // The printed command works.
        preg_match('/(wp --path=.* db reset --yes && wp .* db import - < \'[^\']+\')/', $result['out'], $match);
        unlink("{$this->h->dir}/flags/fail-mysql");
        $this->assertWorks($this->h->spawn(['sh', '-c', $match[1]]));
        $this->assertUntouched();
    }
}
