<?php
/**
 * Keeps a local copy of a production WordPress site from reaching the outside:
 * email, WP-Cron, Action Scheduler, the WordPress HTTP API and cURL.
 *
 * Required from a local wp-config.php, after the DB_*, WP_ENVIRONMENT_TYPE and
 * MOX3_SYNC constants. Does nothing unless the environment type is `local`.
 *
 * Everything sits inside one closure: a function declared at the top level would
 * exist even on production, and WP-CLI turns wp-config variables into globals.
 */
(static function (): void {
    // Same rule as wp_get_environment_type(), which is not loaded yet.
    $type = defined('WP_ENVIRONMENT_TYPE') && WP_ENVIRONMENT_TYPE ? WP_ENVIRONMENT_TYPE : getenv('WP_ENVIRONMENT_TYPE');
    if ($type !== 'local' || defined('MOX3_SAFETY')) {
        return;
    }

    $hook = static function (string $tag, callable $callback, int $args = 1): void {
        if (function_exists('add_filter')) {
            add_filter($tag, $callback, PHP_INT_MAX, $args);
        } else {
            // WordPress turns these into real hooks before any plugin loads.
            $GLOBALS['wp_filter'][$tag][PHP_INT_MAX][] = ['function' => $callback, 'accepted_args' => $args];
        }
    };

    // Email. wp_mail() is declared here so a mail plugin cannot replace it with
    // its own; pre_wp_mail covers the case where something else declared it first.
    $blockMail = static function ($subject): bool {
        error_log('[mox3 safety] blocked email: '.preg_replace('/[\x00-\x1f]+/', ' ', is_scalar($subject) ? (string) $subject : ''));

        return false;
    };
    if (! function_exists('wp_mail')) {
        $GLOBALS['mox3_block_mail'] = $blockMail;
        function wp_mail($to, $subject = '', $message = '', $headers = '', $attachments = [], $embeds = [])
        {
            return $GLOBALS['mox3_block_mail']($subject);
        }
    }
    $hook('pre_wp_mail', static fn ($pre, $atts = []) => $blockMail($atts['subject'] ?? ''), 2);

    // Scheduled work.
    defined('DISABLE_WP_CRON') || define('DISABLE_WP_CRON', true);
    $hook('pre_get_ready_cron_jobs', static fn () => []);
    $hook('action_scheduler_queue_runner_concurrent_batches', static fn () => 0);
    if (class_exists('WP_CLI', false)) {
        foreach (['cron event run', 'action-scheduler run', 'action-scheduler action run'] as $command) {
            WP_CLI::add_hook("before_invoke:{$command}", static function () use ($command): void {
                WP_CLI::error("`wp {$command}` is blocked on a local copy (mox3 safety).");
            });
        }
    }

    // HTTP. The allowed names never leave this machine, and never come from the
    // database, which holds production URLs during a pull.
    $hook('pre_http_request', static function ($pre, $args, $url) {
        $host = strtolower(trim((string) parse_url((string) $url, PHP_URL_HOST), '[]'));
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true) || preg_match('/\.(test|localhost)\z/', $host)) {
            return $pre;
        }

        return new WP_Error('mox3_blocked', "Blocked on a local copy (mox3 safety): {$host}");
    }, 3);
    defined('WP_HTTP_BLOCK_EXTERNAL') || define('WP_HTTP_BLOCK_EXTERNAL', true);
    defined('WP_ACCESSIBLE_HOSTS') || define('WP_ACCESSIBLE_HOSTS', 'localhost,127.0.0.1,*.test,*.localhost');

    // Direct cURL and SDKs: a proxy where nothing listens. PHP undoes putenv() at
    // the end of each request. Uppercase HTTP_PROXY is a request header under a
    // web server, so only the command line gets it.
    $proxies = ['http_proxy', 'https_proxy', 'all_proxy', 'HTTPS_PROXY', 'ALL_PROXY'];
    if (PHP_SAPI === 'cli') {
        $proxies[] = 'HTTP_PROXY';
    }
    foreach ($proxies as $name) {
        putenv("{$name}=http://127.0.0.1:9");
        $_SERVER[$name] = 'http://127.0.0.1:9';
    }
    foreach (['no_proxy', 'NO_PROXY'] as $name) {
        putenv("{$name}=localhost,127.0.0.1,::1,.test,.localhost");
        $_SERVER[$name] = 'localhost,127.0.0.1,::1,.test,.localhost';
    }

    // `wp mox3 pull` compares this with the database it is about to replace, so a
    // web server on another wp-config.php cannot pass for this one.
    define('MOX3_SAFETY', defined('DB_HOST') && defined('DB_NAME') ? hash('sha256', DB_HOST.'|'.DB_NAME) : 'no-database');

    if (PHP_SAPI === 'cli') {
        return;
    }
    if (! headers_sent()) {
        header('X-Mox3-Safety: '.MOX3_SAFETY);
    }

    // Uploads are not copied: send the browser to production for a missing one.
    $source = defined('MOX3_SYNC') && is_array(MOX3_SYNC) ? (string) (MOX3_SYNC['url'] ?? '') : '';
    $path = strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?');
    $file = rawurldecode((string) $path);
    if ($source !== '' && ! headers_sent()
        && in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)
        && preg_match('#\A/wp-content/uploads/[^\x00-\x1f\\\\]+\.[a-z0-9]+\z#i', $file)
        && ! preg_match('#\.\.|\.ph(p|tml|ar)#i', $file)
        && ! is_file(($_SERVER['DOCUMENT_ROOT'] ?? '').$file)) {
        header('Location: '.rtrim($source, '/').$path, true, 302);
        exit;
    }
})();
