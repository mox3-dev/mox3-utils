<?php
/**
 * Runs inside the LOCAL site through `wp eval-file`. Reports what the site says
 * about itself and whether safety.php is really blocking. Never runs remotely.
 */
global $wpdb;

$server = $wpdb->get_row('SELECT @@server_uuid AS uuid, DATABASE() AS db', ARRAY_A) ?: [];
$http = apply_filters('pre_http_request', false, ['method' => 'GET'], 'https://mox3-safety-check.invalid/');

echo "\nMOX3PROBE ".base64_encode((string) json_encode([
    'environment' => wp_get_environment_type(),
    'abspath' => ABSPATH,
    'db_host' => DB_HOST,
    'db_name' => DB_NAME,
    'uuid' => $server['uuid'] ?? '',
    'db' => $server['db'] ?? '',
    'prefix' => $wpdb->prefix,
    'home' => untrailingslashit(home_url()),
    'multisite' => is_multisite(),
    'object_cache' => (bool) wp_using_ext_object_cache(),
    'safety' => [
        'loaded' => defined('MOX3_SAFETY') && MOX3_SAFETY === hash('sha256', DB_HOST.'|'.DB_NAME),
        'email' => apply_filters('pre_wp_mail', null, ['subject' => 'mox3 pull safety check']) === false,
        'http' => is_wp_error($http) && $http->get_error_code() === 'mox3_blocked',
        'cron' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON && apply_filters('pre_get_ready_cron_jobs', null) === [],
        'action scheduler' => (int) apply_filters('action_scheduler_queue_runner_concurrent_batches', 1) === 0,
        'curl' => getenv('https_proxy') === 'http://127.0.0.1:9' && getenv('http_proxy') === 'http://127.0.0.1:9',
    ],
    'sync' => defined('MOX3_SYNC') ? MOX3_SYNC : null,
]))."\n";
