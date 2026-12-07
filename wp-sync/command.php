<?php
/**
 * Registers `wp mox3 pull`. Loaded by `require:` in ~/.wp-cli/config.yml, so it
 * runs on every wp call: keep it to the registration.
 */
if (! class_exists('WP_CLI', false)) {
    return;
}

WP_CLI::add_command('mox3 pull', static function (array $args, array $assoc): void {
    foreach (['Shell', 'Remote', 'Dump', 'Urls', 'Sync'] as $file) {
        require_once __DIR__."/{$file}.php";
    }

    try {
        $sync = new Mox3\WpSync\Sync(ABSPATH, (string) realpath($GLOBALS['argv'][0]), static fn (string $line) => WP_CLI::log($line));
        $sync->run(isset($assoc['dump-only']), Mox3\WpSync\Sync::replaceOption($assoc, $GLOBALS['argv']));
    } catch (Throwable $e) {
        WP_CLI::error($e->getMessage());
    }

    WP_CLI::success('Done.');
}, [
    'when' => 'before_wp_load',
    'shortdesc' => 'Replaces the local database with a copy of production. Never writes to production.',
    'synopsis' => [[
        'type' => 'flag',
        'name' => 'dump-only',
        'optional' => true,
        'description' => 'Download and check the production dump, then stop. Changes no database.',
    ], [
        'type' => 'assoc',
        'name' => 'replace',
        'value' => ['name' => 'database', 'optional' => false],
        'optional' => true,
        'description' => 'Replace this local database without asking. It has to be the name of the one the pull would replace. All other checks stay, and a failed import is still undone. A successful one is not: its backup is deleted. An agent uses it only after the owner says yes to that one import.',
    ]],
]);
