<?php

namespace Mox3\WpSync\Tests\Support;

use mysqli;
use RuntimeException;

/**
 * A throwaway world: a MySQL server with no network port, a "local" and a
 * "production" WordPress, a web server and a fake ssh. Everything lives in one
 * temp directory. The machine's own MySQL, wp-cli config and ssh are never used.
 */
final class Harness
{
    /** Never resolves (RFC 2606), so nothing can leak to a real site. */
    public const REMOTE_URL = 'https://prod.invalid';

    private static ?self $instance = null;

    public string $dir;

    public string $socket;

    public string $localUrl;

    public int $port;

    /** A second web server that stands in for the outside world. */
    public int $outsidePort;

    /** @var list<resource> */
    private array $processes = [];

    private string $baseLocal;

    private string $baseRemote;

    public static function missing(): ?string
    {
        foreach (['mysqld', 'mysql', 'mysqldump', 'wp'] as $program) {
            if (self::which($program) === null) {
                return "{$program} is not installed";
            }
        }

        if (! is_executable('/usr/bin/expect')) {
            return 'expect is not installed';
        }

        return self::tarball() === null ? 'no WordPress in the wp-cli cache' : null;
    }

    public static function get(): self
    {
        return self::$instance ??= new self;
    }

    private function __construct()
    {
        // Short: macOS limits a socket path to 104 characters.
        $this->dir = (string) realpath(sys_get_temp_dir()).'/mwps'.bin2hex(random_bytes(3));
        mkdir($this->dir, 0700);
        mkdir("{$this->dir}/bin");
        mkdir("{$this->dir}/home");
        register_shutdown_function(fn () => $this->close());

        $this->startMysql();
        $this->writeShims();

        $this->port = self::freePort();
        $this->localUrl = "http://127.0.0.1:{$this->port}";

        mkdir("{$this->dir}/core");
        self::exec(['tar', 'xzf', self::tarball(), '-C', "{$this->dir}/core", '--strip-components', '1']);
        mkdir("{$this->dir}/remote/sites", 0700, true);
        self::exec(['cp', '-Rc', "{$this->dir}/core", $this->localPath()]);
        self::exec(['cp', '-Rc', "{$this->dir}/core", $this->remotePath()]);

        $this->remoteConfig();
        $this->localConfig();
        $this->install($this->remotePath(), self::REMOTE_URL);
        $this->install($this->localPath(), $this->localUrl);
        $this->seed();
        $this->startWeb();

        // Let the local site do its first-visit writes before the baseline.
        $this->get_('/');
        $this->wp(['eval', 'echo 1;']);
        $this->baseLocal = $this->snapshot('site_local');
        $this->baseRemote = $this->snapshot('site_remote');
    }

    public function localPath(): string
    {
        return "{$this->dir}/local";
    }

    public function remotePath(): string
    {
        return "{$this->dir}/remote/sites/prod";
    }

    public function stateDir(): string
    {
        return "{$this->dir}/home/.local/share/mox3-wp-sync/site_local";
    }

    /** Back to the starting point. Call from setUp(). */
    public function reset(): void
    {
        $this->load('site_local', $this->baseLocal);
        $this->load('site_remote', $this->baseRemote);
        $this->localConfig();
        $this->remoteConfig();
        self::exec(['rm', '-rf', "{$this->dir}/home/.local", "{$this->localPath()}/wp-content/mu-plugins", "{$this->dir}/flags"]);
        mkdir("{$this->dir}/flags");
        mkdir("{$this->localPath()}/wp-content/mu-plugins");
        foreach (['ssh.log', 'mail.log'] as $log) {
            file_put_contents("{$this->dir}/{$log}", '');
        }
    }

    /** @param array<string, mixed> $sync */
    public function localConfig(array $sync = [], string $type = 'local', bool $safety = true, string $extra = '', ?string $host = null): void
    {
        $sync += [
            'ssh' => 'prod', 'path' => 'sites/prod', 'url' => self::REMOTE_URL,
            'structure_only' => ['logs', 'not_there'],
            'clear_options' => ['secret_mailer', 'kit_%'],
            'clear_usermeta' => ['%kit_%'],
        ];
        $this->config(
            $this->localPath(), 'site_local', $host ?? "localhost:{$this->socket}",
            ($type === '' ? '' : "define('WP_ENVIRONMENT_TYPE', '{$type}');\n")
            .'define(\'MOX3_SYNC\', '.var_export($sync, true).");\n"
            .$extra."\n"
            .($safety ? 'require '.var_export(dirname(__DIR__, 2).'/safety.php', true).";\n" : '')
        );
    }

    public function remoteConfig(string $extra = ''): void
    {
        // No DISABLE_WP_CRON: production may have WP-Cron on.
        $this->config($this->remotePath(), 'site_remote', "localhost:{$this->socket}", "define('WP_HTTP_BLOCK_EXTERNAL', true);\n{$extra}\n");
    }

    private function config(string $path, string $db, string $host, string $lines): void
    {
        file_put_contents("{$path}/wp-config.php", "<?php\n"
            ."define('DB_NAME', '{$db}');\ndefine('DB_USER', 'mox3test');\ndefine('DB_PASSWORD', '');\ndefine('DB_HOST', '{$host}');\n"
            ."define('DB_CHARSET', 'utf8mb4');\ndefine('DB_COLLATE', '');\n\$table_prefix = 'wp_';\n"
            .$lines
            ."if (! defined('ABSPATH')) { define('ABSPATH', __DIR__.'/'); }\nrequire_once ABSPATH.'wp-settings.php';\n");
    }

    public function muPlugin(string $code): void
    {
        file_put_contents("{$this->localPath()}/wp-content/mu-plugins/test.php", "<?php\n{$code}\n");
    }

    /**
     * @param  list<string>  $args
     * @return array{code: int, out: string, err: string}
     */
    public function wp(array $args, ?string $path = null, array $env = []): array
    {
        return $this->spawn(["{$this->dir}/bin/wp", '--path='.($path ?? $this->localPath()), ...$args], $env);
    }

    /**
     * `wp mox3 pull`, answering the prompt at a real (pseudo) terminal.
     *
     * @param  list<string>  $args
     * @return array{code: int, out: string, err: string}
     */
    public function pull(array $args = [], string $answer = 'y', array $env = []): array
    {
        file_put_contents("{$this->dir}/answer.exp", <<<'EXP'
            set timeout 180
            set answer [lindex $argv 0]
            spawn -noecho {*}[lrange $argv 1 end]
            expect {
                "y/N\] " { send "$answer\r"; exp_continue }
                timeout { exit 99 }
                eof
            }
            exit [lindex [wait] 3]
            EXP);

        return $this->spawn(['/usr/bin/expect', '-f', "{$this->dir}/answer.exp", $answer, "{$this->dir}/bin/wp", '--path='.$this->localPath(), 'mox3', 'pull', ...$args], $env);
    }

    /** @return array<string, string> */
    public function env(array $extra = []): array
    {
        return $extra + [
            'HOME' => "{$this->dir}/home",
            'PATH' => "{$this->dir}/bin:".getenv('PATH'),
            'TMPDIR' => "{$this->dir}/",
            'WP_CLI_CONFIG_PATH' => "{$this->dir}/wp-cli.yml",
            'WP_CLI_CACHE_DIR' => "{$this->dir}/cache",
            'WP_CLI_DISABLE_AUTO_CHECK_UPDATE' => '1',
            'H' => $this->dir,
            'TERM' => 'dumb',
        ];
    }

    /**
     * @param  list<string>  $argv
     * @return array{code: int, out: string, err: string}
     */
    public function spawn(array $argv, array $env = [], ?string $stdin = null): array
    {
        $out = tmpfile();
        $err = tmpfile();
        $process = proc_open($argv, [['file', $stdin ?? '/dev/null', 'r'], $out, $err], $pipes, "{$this->dir}/home", $this->env($env));
        $code = proc_close($process);
        rewind($out);
        rewind($err);

        return ['code' => $code, 'out' => stream_get_contents($out), 'err' => stream_get_contents($err)];
    }

    /** @return array{status: int, headers: string, body: string} */
    public function get_(string $path): array
    {
        $curl = curl_init($this->localUrl.$path);
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 60]);
        $response = (string) curl_exec($curl);
        $size = curl_getinfo($curl, CURLINFO_HEADER_SIZE);

        return ['status' => curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => substr($response, 0, $size), 'body' => substr($response, $size)];
    }

    public function db(string $name = ''): mysqli
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        $db = new mysqli('localhost', 'mox3test', '', $name, 0, $this->socket);
        // Old WordPress data holds zero dates, which a new server refuses.
        $db->query("SET SESSION sql_mode=''");
        $db->set_charset('utf8mb4');

        return $db;
    }

    /** @return list<string> first column */
    public function column(string $db, string $sql): array
    {
        return array_column($this->db($db)->query($sql)->fetch_all(), 0);
    }

    public function remoteSql(string $sql): void
    {
        $this->runSql('site_remote', $sql);
    }

    public function localSql(string $sql): void
    {
        $this->runSql('site_local', $sql);
    }

    private function runSql(string $name, string $sql): void
    {
        $db = $this->db($name);
        $db->multi_query($sql);
        while ($db->more_results()) {
            $db->next_result();
        }
    }

    /** Structure and rows, minus what any page view changes. */
    public function checksum(string $name): string
    {
        $db = $this->db($name);
        $all = '';
        foreach ($this->column($name, 'SHOW TABLES') as $table) {
            $all .= preg_replace('/ AUTO_INCREMENT=\d+/', '', $db->query("SHOW CREATE TABLE `{$table}`")->fetch_row()[1]);
            $rows = [];
            foreach ($db->query("SELECT * FROM `{$table}`")->fetch_all(MYSQLI_ASSOC) as $row) {
                if ($table === 'wp_options' && preg_match('/^(cron$|_transient|_site_transient)/', $row['option_name'])) {
                    continue;
                }
                $rows[] = json_encode(array_map(fn ($cell) => $cell === null ? null : bin2hex((string) $cell), $row));
            }
            sort($rows);
            $all .= $table.implode("\n", $rows);
        }

        return sha1($all);
    }

    /** @return list<string> the remote command lines ssh was given */
    public function sshLog(): array
    {
        return array_values(array_filter(explode("\n", (string) file_get_contents("{$this->dir}/ssh.log"))));
    }

    public function flag(string $name, string $content = ''): void
    {
        file_put_contents("{$this->dir}/flags/{$name}", $content);
    }

    private function startMysql(): void
    {
        $this->socket = "{$this->dir}/s";
        $mysqld = self::which('mysqld');
        self::exec([$mysqld, '--no-defaults', '--initialize-insecure', "--datadir={$this->dir}/data", "--log-error={$this->dir}/init.log"]);
        $this->processes[] = proc_open(
            [$mysqld, '--no-defaults', "--datadir={$this->dir}/data", "--socket={$this->socket}", '--skip-networking', '--mysqlx=OFF', "--pid-file={$this->dir}/pid", "--log-error={$this->dir}/mysql.log", '--innodb-flush-log-at-trx-commit=0'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes
        );
        for ($i = 0; ; $i++) {
            try {
                mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
                $db = @new mysqli('localhost', 'root', '', '', 0, $this->socket);
                break;
            } catch (\mysqli_sql_exception $e) {
                if ($i > 300) {
                    throw new RuntimeException('The throwaway MySQL did not start: '.@file_get_contents("{$this->dir}/mysql.log"));
                }
                usleep(100000);
            }
        }
        $db->query("CREATE USER mox3test@localhost IDENTIFIED BY ''");
        $db->query('GRANT ALL ON *.* TO mox3test@localhost WITH GRANT OPTION');
        $db->query('CREATE DATABASE site_local');
        $db->query('CREATE DATABASE site_remote');
    }

    private function writeShims(): void
    {
        $php = escapeshellarg(PHP_BINARY);
        $wp = escapeshellarg(realpath(self::which('wp')));
        // mail() would otherwise reach this Mac's sendmail.
        file_put_contents("{$this->dir}/php.ini", "error_reporting=24575\nsendmail_path=\"{$this->dir}/bin/sendmail\"\n");
        $this->script('sendmail', 'cat >> "$H/mail.log"');

        // One wp for both sites: sh launcher for the outer call and the fake server.
        $this->script('wp', "exec env PHP_INI_SCAN_DIR= {$php} -d error_reporting=24575 -d sendmail_path=\"\$H/bin/sendmail\" {$wp} \"\$@\"");
        file_put_contents("{$this->dir}/wp-cli.yml", "require:\n  - ".dirname(__DIR__, 2)."/command.php\n");

        // ssh joins its arguments with spaces and the server's shell splits them
        // again. The "server" has its own wp config: no mox3 command there.
        $this->script('ssh', <<<'SH'
            while [ $# -gt 0 ]; do
                case "$1" in -o) shift 2;; -*) shift;; *) break;; esac
            done
            echo "$*" >> "$H/ssh.log"
            shift
            [ -f "$H/flags/ssh-exit" ] && { echo "Connection refused" >&2; exit 255; }
            export WP_CLI_CONFIG_PATH=/dev/null/none HOME="$H/remote" PATH="$H/remote-bin:$PATH"
            cd "$H/remote"
            case "$*" in
                *"db export"*)
                    [ -f "$H/flags/dump-notice" ] && echo "PHP Notice: something"
                    [ -f "$H/flags/dump-sandbox" ] && printf '/*M!999999\\- enable the sandbox mode */ \n'
                    if [ -f "$H/flags/dump-cut" ]; then sh -c "$*" | head -c 15000; exit 0; fi
                    if [ -f "$H/flags/dump-extra" ]; then sh -c "$*" | perl -pe 'BEGIN { local $/; open F, "<", "$ENV{H}/flags/dump-extra"; $x = <F> } print $x if /^-- Dump completed/'; exit 0; fi
                    ;;
            esac
            exec sh -c "$*"
            SH);

        // WP Engine's wp: it looks at the folder it runs in, not at --path, and
        // complains on stdout.
        mkdir("{$this->dir}/remote-bin");
        $this->script('../remote-bin/wp', <<<'SH'
            [ "$(pwd -P)" = "$H/remote" ] && { echo "ERROR: Unable to determine the document root."; exit 3; }
            exec "$H/bin/wp" "$@"
            SH);

        // Test hooks in front of the real clients, on the local side.
        foreach (['mysql', 'mysqldump'] as $program) {
            $real = escapeshellarg(self::which($program));
            $this->script($program, <<<SH
                case "\$PWD" in "\$H"/remote*) ;; *) if [ -f "\$H/flags/fail-{$program}" ]; then echo "injected {$program} failure" >&2; exit 7; fi; [ -f "\$H/flags/slow-{$program}" ] && sleep 1;; esac
                exec {$real} "\$@"
                SH);
        }
    }

    private function script(string $name, string $body): void
    {
        file_put_contents("{$this->dir}/bin/{$name}", "#!/bin/bash\n{$body}\n");
        chmod("{$this->dir}/bin/{$name}", 0700);
    }

    private function install(string $path, string $url): void
    {
        $result = $this->wp(['core', 'install', "--url={$url}", '--title=Test', '--admin_user=admin', '--admin_password=admin', '--admin_email=admin@prod.invalid', '--skip-email'], $path);
        if ($result['code'] !== 0) {
            throw new RuntimeException("wp core install failed: {$result['out']}{$result['err']}");
        }
    }

    private function seed(): void
    {
        $this->localSql("CREATE TABLE wp_only_local (id INT PRIMARY KEY, v VARBINARY(20)); INSERT INTO wp_only_local VALUES (1, 0x00FF27); UPDATE wp_options SET option_value='Local title' WHERE option_name='blogname'");

        $u = self::REMOTE_URL;
        $serialized = serialize(['link' => "{$u}/page", 'deep' => ['www' => 'http://www.prod.invalid/x', 'emoji' => "\u{1F600} {$u}"]]);
        $kadence = '<!-- wp:kadence/x {"url":"https:\\/\\/prod.invalid\\/a.jpg"} --> '.$u.'/b '.rawurlencode("{$u}/c").' //www.prod.invalid/d name@prod.invalid https://app.prod.invalid/e';
        $db = $this->db('site_remote');
        $add = $db->prepare('INSERT INTO wp_options (option_name, option_value, autoload) VALUES (?, ?, "off")');
        foreach (['my_links' => $serialized, 'secret_mailer' => 'k', 'kit_one' => 'k', 'kitten' => 'stay', 'secretXmailer' => 'stay', '_transient_token' => 'k'] as $name => $value) {
            $add->execute([$name, $value]);
        }
        $db->prepare('INSERT INTO wp_posts (post_content, post_title, post_excerpt, to_ping, pinged, post_content_filtered, guid) VALUES (?, "kadence", "", "", "", "", ?)')->execute([$kadence, "{$u}/?p=99"]);
        $this->remoteSql("INSERT INTO wp_usermeta (user_id, meta_key, meta_value) VALUES (1,'session_tokens','x'),(1,'_application_passwords','x'),(1,'wp_kit_token','x'),(1,'keepme','x');"
            ."CREATE TABLE wp_logs (id INT PRIMARY KEY, line TEXT); INSERT INTO wp_logs VALUES (1,'{$u} private');"
            ."UPDATE wp_options SET option_value='Production title' WHERE option_name='blogname'");
    }

    private function startWeb(): void
    {
        file_put_contents("{$this->dir}/router.php", <<<'PHP'
            <?php
            $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
            if ($path !== '/' && is_file($_SERVER['DOCUMENT_ROOT'].$path)) { return false; }
            require $_SERVER['DOCUMENT_ROOT'].'/index.php';
            PHP);
        $this->processes[] = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=24575', '-d', 'opcache.enable=0', '-d', 'sendmail_path='.$this->dir.'/bin/sendmail', '-S', "127.0.0.1:{$this->port}", '-t', $this->localPath(), "{$this->dir}/router.php"],
            [['file', '/dev/null', 'r'], ['file', "{$this->dir}/web.log", 'w'], ['file', "{$this->dir}/web.log", 'a']], $pipes, $this->dir, $this->env()
        );
        $this->outsidePort = self::freePort();
        $this->processes[] = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->outsidePort}", '-t', "{$this->dir}/core"],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes, $this->dir, $this->env()
        );
        foreach ([$this->port, $this->outsidePort] as $port) {
            for ($i = 0; $i < 100 && ! @fsockopen('127.0.0.1', $port); $i++) {
                usleep(50000);
            }
        }
    }

    private function snapshot(string $name): string
    {
        $file = "{$this->dir}/{$name}.base";
        $result = $this->spawn([self::which('mysqldump'), '--no-defaults', '-umox3test', "-S{$this->socket}", '--hex-blob', '--set-gtid-purged=OFF', "--result-file={$file}", $name]);
        if ($result['code'] !== 0) {
            throw new RuntimeException($result['err']);
        }

        return $file;
    }

    private function load(string $name, string $file): void
    {
        $this->db()->query("DROP DATABASE IF EXISTS `{$name}`");
        $this->db()->query("CREATE DATABASE `{$name}`");
        $result = $this->spawn([self::which('mysql'), '--no-defaults', '-umox3test', "-S{$this->socket}", $name], [], $file);
        if ($result['code'] !== 0) {
            throw new RuntimeException($result['err']);
        }
    }

    private function close(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
        }
        foreach ($this->processes as $process) {
            proc_close($process);
        }
        if (! getenv('MOX3_KEEP')) {
            exec('rm -rf '.escapeshellarg($this->dir));
        }
    }

    public static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');

        return (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
    }

    /** @param list<string> $argv */
    public static function exec(array $argv): void
    {
        exec(implode(' ', array_map(escapeshellarg(...), $argv)).' 2>&1', $output, $code);
        if ($code !== 0) {
            throw new RuntimeException("{$argv[0]} failed: ".implode("\n", $output));
        }
    }

    public static function which(string $program): ?string
    {
        foreach (explode(':', (string) getenv('PATH')) as $dir) {
            if (is_executable("{$dir}/{$program}") && is_file("{$dir}/{$program}")) {
                return "{$dir}/{$program}";
            }
        }

        return null;
    }

    private static function tarball(): ?string
    {
        $found = glob(getenv('HOME').'/.wp-cli/cache/core/wordpress-7*.tar.gz') ?: [];
        usort($found, 'version_compare');

        return $found ? end($found) : null;
    }
}
