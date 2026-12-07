<?php

// db:sync-production in a process of its own, so that a test can send it signals: run-sync.php <setup file>
// The setup file is JSON: autoload, storage, config (key => value) and arguments.

use Illuminate\Contracts\Console\Kernel;
use Mox3\Utils\Mox3UtilsServiceProvider;
use Orchestra\Testbench\Foundation\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;

posix_setsid(); // a process group of its own, like a command started in a terminal

$setup = json_decode((string) file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
require $setup['autoload'];

$app = Application::create(options: ['load_environment_variables' => false]);
$app->useStoragePath($setup['storage']);
$app->register(Mox3UtilsServiceProvider::class);
foreach ($setup['config'] as $key => $value) {
    $app['config']->set($key, $value);
}

$kernel = $app->make(Kernel::class);
// What a real artisan does: it makes Symfony install its own signal handlers.
$kernel->rerouteSymfonyCommandEvents();

exit($kernel->handle(new ArgvInput(['artisan', 'db:sync-production', ...$setup['arguments']]), new ConsoleOutput));
