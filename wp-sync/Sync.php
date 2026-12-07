<?php

namespace Mox3\WpSync;

use RuntimeException;
use Throwable;

final class Sync
{
    private const CORE = ['options', 'posts', 'users'];

    private Shell $shell;

    private string $dir;

    /** Set while the local database may be half replaced: the backup to go back to. */
    private ?string $restoreFrom = null;

    /** This run's finished backup, until the pull succeeds. */
    private ?string $backup = null;

    /** @var ?resource held until the process ends, so through a restore too */
    private $lock = null;

    /** @var list<string> files to delete however the run ends */
    private array $temporary = [];

    /** @param callable(string): void $log */
    public function __construct(private string $root, private string $wpCli, private $log)
    {
        $this->root = rtrim($root, '/');
        $this->shell = new Shell;
        // For the endings no catch sees, such as running out of memory.
        register_shutdown_function(function (): void {
            $this->shell->stop();
            try {
                $this->restore();
            } catch (Throwable $e) {
                $this->say($e->getMessage());
            } finally {
                $this->tidy();
            }
        });
    }

    /**
     * The database named by --replace, or null without it. The option has to be typed
     * for each pull: a wp-cli config file can give any command standing options, and
     * those reach $assoc but not $argv.
     *
     * @param  array<string, mixed>  $assoc
     * @param  list<string>  $argv
     */
    public static function replaceOption(array $assoc, array $argv): ?string
    {
        $typed = array_values(preg_grep('/\A--replace(=|\z)/', $argv));
        if (! array_key_exists('replace', $assoc) && ! $typed) {
            return null;
        }
        if (count($typed) > 1) {
            throw new RuntimeException('Give --replace once.');
        }
        if (! $typed || $typed[0] !== '--replace='.(is_string($assoc['replace'] ?? null) ? $assoc['replace'] : '')) {
            throw new RuntimeException('--replace works only on the command line, as --replace=<database>. Nothing was replaced.');
        }
        if ($typed[0] === '--replace=') {
            throw new RuntimeException('--replace needs the name of the local database.');
        }
        if (isset($assoc['dump-only'])) {
            throw new RuntimeException('--replace and --dump-only cannot be combined.');
        }

        return $assoc['replace'];
    }

    /** @param ?string $replace the database to replace without asking */
    public function run(bool $dumpOnly, ?string $replace = null): void
    {
        try {
            $this->pull($dumpOnly, $replace);
        } catch (Throwable $e) {
            if ($this->restoreFrom !== null) {
                $this->say('Failed: '.$e->getMessage());
                $this->restore();
                $this->prune();
                throw new RuntimeException($e->getMessage().' The local database was restored from its backup.', 0, $e);
            }
            $this->prune();
            throw $e;
        } finally {
            $this->tidy();
        }
    }

    private function tidy(): void
    {
        foreach ($this->temporary as $file) {
            is_file($file) && unlink($file);
        }
    }

    /**
     * After a failure that left the local database whole: keeps this run's backup and
     * the two newest others. A backup marked as needed is never deleted or counted.
     */
    private function prune(): void
    {
        if ($this->backup === null) {
            return;
        }
        $others = array_filter(
            glob("{$this->dir}/backup-*.sql") ?: [],
            fn (string $file): bool => $file !== $this->backup && ! file_exists("{$file}.needed")
        );
        sort($others);
        foreach (array_slice($others, 0, -2) as $old) {
            @unlink($old) || $this->say("Could not delete {$old}");
        }
    }

    private function pull(bool $dumpOnly, ?string $replace): void
    {
        $this->workIn($this->home());

        // 1. Local.
        $local = $this->checkLocal(! $dumpOnly);
        if ($replace !== null && $replace !== $local['db_name']) {
            throw new RuntimeException("--replace names '{$replace}', but this site's database is '{$local['db_name']}'. Nothing was replaced.");
        }
        $this->workIn($this->home()."/{$local['db_name']}");
        $this->lock = fopen("{$this->dir}/lock", 'c') ?: null;
        if (! $this->lock || ! flock($this->lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Another pull into this database is running.');
        }

        // 2. Remote.
        $config = $local['sync'];
        $prefix = $local['prefix'];
        $remote = new Remote($this->shell, $config['ssh'], $config['path']);
        $found = $remote->probe($prefix);
        $home = rtrim($found['home'][0] ?? '', '/');
        if ($home !== $config['url']) {
            throw new RuntimeException("The server says it is '{$home}', but MOX3_SYNC says '{$config['url']}'.");
        }
        self::refuseUnsupported('Production', $found, $prefix);

        // 3. Dump.
        $dump = $this->download($remote, $found['table'] ?? [], $prefix, $config['structure_only']);
        if ($dumpOnly) {
            $this->say("Dump: {$dump}");

            return;
        }
        $this->temporary[] = $dump;

        // 4. Confirm.
        $backup = "{$this->dir}/backup-".date('Ymd-His').'.sql';
        $this->confirm([
            "From:     {$home}",
            "To:       {$local['home']}",
            "Database: {$local['db_name']} on {$local['db_host']} (everything in it is replaced)",
            "Backup:   {$backup}",
            '          Kept only until the import succeeds, then deleted: there is no undo.',
        ], $local['db_name'], $replace);

        // 5. Back up.
        $this->backup($backup, $prefix);

        // 6. Replace.
        $again = $this->checkLocal(true);
        foreach (['db_host', 'db_name', 'uuid', 'prefix', 'home'] as $key) {
            if ($again[$key] !== $local[$key]) {
                throw new RuntimeException("The local site changed during the pull ({$key}). Nothing was replaced.");
            }
        }
        $this->shell->checkInterrupt();
        // A file, so that it outlasts this process. See prune().
        self::flush("{$backup}.needed");
        $this->restoreFrom = $backup;
        $this->say('Replacing the local database...');
        $this->replaceWith($dump);

        // 7. Clear, before anything loads WordPress on this data.
        $this->say('Clearing sessions, scheduled jobs and secrets...');
        $this->query(self::clearSql($prefix, $config['clear_options'], $config['clear_usermeta']));

        // 8. Addresses.
        $this->say('Changing addresses...');
        $pairs = Urls::pairs($config['url'], $local['home']);
        foreach ($pairs as $old => $new) {
            $this->wpOrFail(['search-replace', $old, $new, '--all-tables-with-prefix', '--precise', '--skip-columns=guid', '--skip-plugins', '--skip-themes', '--quiet'], 'Changing addresses');
        }

        // 9. Verify.
        $this->verify($local, array_keys($pairs));
        $this->shell->checkInterrupt();
        $this->restoreFrom = null;

        // 10. Delete the backup: nothing can need it any more.
        $this->backup = null;
        $this->say("The local database is now a copy of {$home}.");
        if (@unlink($backup)) {
            $this->say('The backup of the previous one was deleted.');
        } else {
            $this->say("Warning: could not delete the backup {$backup}. It is not needed any more: delete it by hand.");
        }
        @unlink("{$backup}.needed");
    }

    /** @return array<string, mixed> what the local site says about itself, all of it acceptable */
    private function checkLocal(bool $safety): array
    {
        // This load is what finds out whether the safety file works, so it brings its
        // own block: WP-Cron would otherwise call whatever address the database holds.
        $block = "defined('DISABLE_WP_CRON')||define('DISABLE_WP_CRON',true);"
            ."\$GLOBALS['wp_filter']['pre_http_request'][1][]=['function'=>fn()=>new WP_Error('mox3_probe','blocked'),'accepted_args'=>0];";
        $result = $this->wp(['eval-file', __DIR__.'/probe.php', '--skip-plugins', '--skip-themes', "--exec={$block}"]);
        $local = preg_match('/^MOX3PROBE (\S+)$/m', $result['out'], $match) ? json_decode((string) base64_decode($match[1]), true) : null;
        if (! is_array($local)) {
            throw new RuntimeException("The local WordPress at {$this->root} does not load: {$result['err']}");
        }

        if ($local['environment'] !== 'local') {
            throw new RuntimeException("This site's environment type is '{$local['environment']}', not 'local'.");
        }
        if (! preg_match('#\A(?=.)(?:(?:localhost|127\.0\.0\.1|\[::1\])?(?::(?:\d+|/[^:]+))?|::1)\z#', $local['db_host'])) {
            throw new RuntimeException("The database host '{$local['db_host']}' is not this machine.");
        }
        foreach (['db_name' => '/\A[A-Za-z0-9_][A-Za-z0-9_-]*\z/', 'prefix' => '/\A[A-Za-z0-9_]+\z/'] as $key => $pattern) {
            if (! preg_match($pattern, $local[$key])) {
                throw new RuntimeException("Unsupported {$key}: '{$local[$key]}'.");
            }
        }
        if ($local['multisite']) {
            throw new RuntimeException('The local site is a multisite, which is not supported.');
        }
        if ($local['object_cache']) {
            throw new RuntimeException('The local site uses a persistent object cache, which may be shared. Remove object-cache.php.');
        }

        // Asked through the mysql client too: that is what does the replacing.
        $found = self::rows($this->query(self::probeSql($local['prefix'])."SELECT 'mox3','server',@@server_uuid;SELECT 'mox3','datadir',@@datadir;SELECT 'mox3','db',DATABASE();"));
        $uuid = $found['server'][0] ?? '';
        $file = rtrim($found['datadir'][0] ?? '', '/').'/auto.cnf';
        $cnf = is_readable($file) ? (string) file_get_contents($file) : '';
        if ($uuid === '' || $uuid !== $local['uuid'] || ! preg_match('/^server-uuid\s*=\s*'.preg_quote($uuid, '/').'\s*$/m', $cnf)) {
            throw new RuntimeException('The database server does not run on this machine (a tunnel also answers as 127.0.0.1).');
        }
        if (($found['db'][0] ?? '') !== $local['db_name'] || $local['db'] !== $local['db_name']) {
            throw new RuntimeException('WordPress and wp-cli do not use the same database.');
        }
        self::refuseUnsupported('The local site', $found, $local['prefix']);

        $local['sync'] = self::config($local['sync']);
        Urls::pairs($local['sync']['url'], $local['home']);

        if ($safety) {
            foreach ($local['safety'] as $name => $active) {
                if (! $active) {
                    throw new RuntimeException("The safety file is not active ({$name}). Require wp-sync/safety.php from wp-config.php.");
                }
            }
            $this->checkWeb($local);
        }

        return $local;
    }

    /** WP-CLI being covered says nothing about the web server. */
    private function checkWeb(array $local): void
    {
        $host = (string) parse_url($local['home'], PHP_URL_HOST);
        $ips = gethostbynamel($host) ?: [];
        if (! $ips || array_filter($ips, static fn (string $ip): bool => ! str_starts_with($ip, '127.'))) {
            throw new RuntimeException("{$local['home']} is not on this machine (".(implode(', ', $ips) ?: 'no address').').');
        }

        $seen = '';
        $curl = curl_init($local['home'].'/?mox3-safety='.bin2hex(random_bytes(8)));
        curl_setopt_array($curl, [
            CURLOPT_PROXY => '',
            CURLOPT_CONNECT_TO => ["::{$ips[0]}:"],
            CURLOPT_TIMEOUT => 30,
            // A .test certificate is self-signed. It only ever connects to this machine.
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_WRITEFUNCTION => static fn ($curl, string $data): int => strlen($data),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$seen): int {
                if (preg_match('/\Ax-mox3-safety:\s*(\S+)/i', $line, $match)) {
                    $seen = $match[1];
                }

                return strlen($line);
            },
        ]);
        curl_exec($curl);
        if (! hash_equals(hash('sha256', $local['db_host'].'|'.$local['db_name']), $seen)) {
            throw new RuntimeException("The safety file is not active for web requests to {$local['home']}.");
        }
    }

    /** @return array{ssh: string, path: string, url: string, structure_only: list<string>, clear_options: list<string>, clear_usermeta: list<string>} */
    private static function config(mixed $config): array
    {
        if (! is_array($config)) {
            throw new RuntimeException('wp-config.php does not define MOX3_SYNC.');
        }
        foreach (['ssh', 'path', 'url'] as $key) {
            if (! is_string($config[$key] ?? null) || $config[$key] === '') {
                throw new RuntimeException("MOX3_SYNC needs '{$key}'.");
            }
        }
        $config['url'] = rtrim($config['url'], '/');
        foreach (['structure_only' => '/\A[A-Za-z0-9_]+\z/', 'clear_options' => '/\A[A-Za-z0-9_%:.-]+\z/', 'clear_usermeta' => '/\A[A-Za-z0-9_%:.-]+\z/'] as $key => $pattern) {
            $config[$key] ??= [];
            foreach (is_array($config[$key]) ? $config[$key] : [null] as $value) {
                if (! is_string($value) || ! preg_match($pattern, $value)) {
                    throw new RuntimeException("MOX3_SYNC '{$key}' has an entry that is not a plain name.");
                }
            }
            $config[$key] = array_values($config[$key]);
        }

        return $config;
    }

    public static function probeSql(string $prefix): string
    {
        return "SET SESSION TRANSACTION READ ONLY;\n"
            ."SELECT 'mox3','table',TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE();\n"
            ."SELECT 'mox3',option_name,option_value FROM `{$prefix}options` WHERE option_name IN ('home','siteurl');\n"
            ."SELECT 'mox3','woocommerce','active' FROM `{$prefix}options` WHERE option_name='active_plugins' AND option_value LIKE '%woocommerce.php%';\n";
    }

    /**
     * The rows our own queries marked; anything else on stdout is ignored.
     *
     * @return array<string, list<string>>
     */
    public static function rows(string $output): array
    {
        $rows = [];
        foreach (explode("\n", $output) as $line) {
            $cells = explode("\t", $line, 3);
            if (count($cells) === 3 && $cells[0] === 'mox3') {
                $rows[$cells[1]][] = $cells[2];
            }
        }

        return $rows;
    }

    /** @param array<string, list<string>> $found */
    private static function refuseUnsupported(string $side, array $found, string $prefix): void
    {
        $tables = $found['table'] ?? [];
        if (in_array("{$prefix}blogs", $tables, true)) {
            throw new RuntimeException("{$side} is a multisite, which is not supported.");
        }
        $shop = array_filter($tables, static fn (string $table): bool => str_starts_with($table, "{$prefix}woocommerce_") || str_starts_with($table, "{$prefix}wc_orders"));
        if ($shop || isset($found['woocommerce'])) {
            throw new RuntimeException("{$side} has WooCommerce: a copy would hold live orders and payment settings.");
        }
    }

    /**
     * @param  list<string>  $tables
     * @param  list<string>  $structureOnly
     */
    private function download(Remote $remote, array $tables, string $prefix, array $structureOnly): string
    {
        $wanted = array_map(static fn (string $name): string => $prefix.$name, $structureOnly);
        foreach (array_diff($wanted, $tables) as $absent) {
            $this->say("Note: production has no table {$absent}.");
        }
        $empty = array_values(array_intersect($wanted, $tables));
        $core = array_map(static fn (string $name): string => $prefix.$name, self::CORE);

        $name = "{$this->dir}/production-".date('Ymd-His');
        $parts = ["{$name}.data.partial", "{$name}.structure.partial", "{$name}.partial"];
        array_push($this->temporary, ...$parts);

        $this->say('Downloading the production database...');
        $remote->dump($parts[0], $empty);
        Dump::check($parts[0], 'production dump', $core, true);
        if ($empty) {
            $remote->dumpStructure($parts[1], $empty);
            Dump::check($parts[1], 'production table structure dump', $empty, true, false);
        }

        $out = Shell::create($parts[2]);
        Dump::append($out, $parts[0]);
        $empty && Dump::append($out, $parts[1]);
        fclose($out);
        rename($parts[2], "{$name}.sql");

        return "{$name}.sql";
    }

    /** @param list<string> $lines */
    private function confirm(array $lines, string $database, ?string $replace): void
    {
        if ($replace === $database) {
            array_map($this->say(...), $lines);

            return;
        }
        if (! posix_isatty(STDIN)) {
            throw new RuntimeException("A pull has to be confirmed at a terminal. Without one, --replace={$database} does it, with the owner's yes to this import.");
        }
        array_map($this->say(...), $lines);
        fwrite(STDOUT, 'Replace the local database? [y/N] ');
        $answer = fgets(STDIN);
        $this->shell->checkInterrupt();
        if (! in_array(strtolower(trim((string) $answer)), ['y', 'yes'], true)) {
            throw new RuntimeException('Not confirmed. Nothing was replaced.');
        }
    }

    private function backup(string $file, string $prefix): void
    {
        $this->say('Backing up the local database...');
        $this->temporary[] = "{$file}.partial";
        // MySQL 26 keeps GTIDs by default, and a dump holding them cannot be loaded
        // back into the server it came from.
        $this->wpOrFail(['db', 'export', '-', '--single-transaction', '--routines', '--events', '--hex-blob', '--set-gtid-purged=OFF'], 'The local backup', null, "{$file}.partial");
        Dump::check("{$file}.partial", 'local backup', array_map(static fn (string $name): string => $prefix.$name, self::CORE), false);
        self::flush("{$file}.partial");
        if (file_exists($file) || ! rename("{$file}.partial", $file)) {
            throw new RuntimeException("Could not save the backup {$file}. Nothing was replaced.");
        }
        $this->backup = $file;
    }

    /** Creates the file if need be, and has it really on disk before the database is replaced. */
    private static function flush(string $file): void
    {
        $handle = fopen($file, 'c');
        if (! $handle || ! fsync($handle)) {
            throw new RuntimeException("Could not write {$file}. Nothing was replaced.");
        }
        fclose($handle);
    }

    private function replaceWith(string $file): void
    {
        $this->wpOrFail(['db', 'reset', '--yes'], 'Emptying the local database');
        $this->wpOrFail(['db', 'import', '-'], 'The import', $file);
    }

    private function restore(): void
    {
        if ($this->restoreFrom === null) {
            return;
        }
        $backup = $this->restoreFrom;
        $this->restoreFrom = null;
        $this->shell->shield();
        $this->say('Restoring the local database. Please wait...');

        try {
            $this->replaceWith($backup);
            @unlink("{$backup}.needed");
        } catch (Throwable $e) {
            $wp = 'wp --path='.escapeshellarg($this->root);
            throw new RuntimeException("THE RESTORE FAILED: {$e->getMessage()}\nThe local database is incomplete. Its backup is {$backup}\nTo restore it, run:\n  {$wp} db reset --yes && {$wp} db import - < ".escapeshellarg($backup), 0, $e);
        }
    }

    /**
     * @param  list<string>  $options
     * @param  list<string>  $usermeta
     */
    private static function clearSql(string $prefix, array $options, array $usermeta): string
    {
        $like = static fn (string $column, array $patterns): string => implode(' OR ', array_map(
            static fn (string $pattern): string => "{$column} LIKE '".str_replace('_', '!_', $pattern)."' ESCAPE '!'",
            $patterns
        ));

        return "DELETE FROM `{$prefix}options` WHERE ".$like('option_name', ['cron', '_transient_%', '_site_transient_%', ...$options]).";\n"
            ."DELETE FROM `{$prefix}usermeta` WHERE ".$like('meta_key', ['session_tokens', '_application_passwords', ...$usermeta]).";\n";
    }

    /**
     * @param  array<string, mixed>  $local
     * @param  list<string>  $old
     */
    private function verify(array $local, array $old): void
    {
        $prefix = $local['prefix'];
        $found = self::rows($this->query(
            self::probeSql($prefix)
            ."SELECT 'mox3','column',CONCAT(c.TABLE_NAME,'.',c.COLUMN_NAME) FROM information_schema.COLUMNS c"
            .' JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME'
            ." WHERE c.TABLE_SCHEMA=DATABASE() AND t.TABLE_TYPE='BASE TABLE' AND LEFT(c.TABLE_NAME,".strlen($prefix).")='{$prefix}'"
            ." AND c.COLUMN_NAME<>'guid' AND (c.DATA_TYPE='varchar' OR c.DATA_TYPE LIKE '%text');\n"
        ));
        if (($found['home'][0] ?? '') !== $local['home'] || ! str_starts_with(($found['siteurl'][0] ?? '').'/', $local['home'].'/')) {
            throw new RuntimeException("The copy's own address did not become {$local['home']}.");
        }

        $sql = '';
        foreach ($found['column'] ?? [] as $column) {
            if (! preg_match('/\A([A-Za-z0-9_$-]+)\.([A-Za-z0-9_$ -]+)\z/', $column, $match)) {
                throw new RuntimeException("Unsupported column name: {$column}");
            }
            [, $table, $field] = $match;
            $tests = array_map(static fn (string $url): string => "INSTR(CAST(`{$field}` AS BINARY),0x".bin2hex($url).')', $old);
            $sql .= "SELECT 'mox3','left','{$column}' FROM `{$table}` WHERE ".implode(' OR ', $tests)." LIMIT 1;\n";
        }
        $left = self::rows($this->query($sql))['left'] ?? [];
        if ($sql === '' || $left) {
            throw new RuntimeException('Production addresses are left in: '.implode(', ', $left).'. If it is a log table, add it to structure_only.');
        }

        $this->checkLocal(true);
    }

    private function query(string $sql): string
    {
        $file = tmpfile();
        fwrite($file, $sql);

        return $this->wpOrFail(['db', 'query', '--skip-column-names'], 'A local database query', stream_get_meta_data($file)['uri'])['out'];
    }

    /**
     * @param  list<string>  $args
     * @return array{code: int, out: string, err: string}
     */
    private function wpOrFail(array $args, string $what, ?string $stdin = null, ?string $stdout = null): array
    {
        $result = $this->wp($args, $stdin, $stdout);
        if ($result['code'] !== 0) {
            throw new RuntimeException("{$what} failed (exit {$result['code']}): ".($result['err'] ?: trim($result['out'])));
        }

        return $result;
    }

    /**
     * wp on the local site, deaf to anything that could point it elsewhere: wp-cli
     * config files can set `ssh:`, and MYSQL_* variables another server.
     *
     * @param  list<string>  $args
     * @return array{code: int, out: string, err: string}
     */
    private function wp(array $args, ?string $stdin = null, ?string $stdout = null): array
    {
        $env = array_filter(getenv(), static fn (string $key): bool => ! preg_match('/\A(MYSQL|LIBMYSQL|MARIADB|WP_CLI_)/', $key), ARRAY_FILTER_USE_KEY);
        $env['WP_CLI_CONFIG_PATH'] = $env['WP_CLI_SYSTEM_SETTINGS_PATH'] = '/dev/null/none';
        $env['WP_CLI_SSH_RUN'] = '1';

        return $this->shell->run(
            [PHP_BINARY, '-d', 'error_reporting=24575', $this->wpCli, "--path={$this->root}", '--skip-packages', ...$args],
            $stdin, $stdout, $env, $this->dir
        );
    }

    private function home(): string
    {
        $home = (string) getenv('HOME');
        if (! str_starts_with($home, '/')) {
            throw new RuntimeException('HOME is not set.');
        }

        return rtrim($home, '/').'/.local/share/mox3-wp-sync';
    }

    private function workIn(string $dir): void
    {
        if (! is_dir($dir) && ! mkdir($dir, 0700, true)) {
            throw new RuntimeException("Could not create {$dir}.");
        }
        chmod($dir, 0700);
        // An empty one here keeps wp from finding another further up.
        is_file("{$dir}/wp-cli.yml") || touch("{$dir}/wp-cli.yml");
        $this->dir = $dir;
    }

    private function say(string $line): void
    {
        ($this->log)($line);
    }
}
