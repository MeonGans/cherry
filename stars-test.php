<?php

// No production Artisan fallback, including during a partial deployment.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (($argv[1] ?? '') === 'secrets') {
    foreach (['STARS_LAB_KEY', 'STARS_LAB_WEBHOOK_SECRET', 'STARS_LAB_ACTIVATION_KEY', 'STARS_LAB_PIN', 'STARS_MIRROR_SECRET'] as $key) {
        echo $key.'='.bin2hex(random_bytes($key === 'STARS_LAB_PIN' ? 12 : 32)).PHP_EOL;
    }
    exit(0);
}
if (! in_array($argv[1] ?? '', [
    'migrate', 'migrate:status', 'stars:catalog', 'stars:design', 'stars:wheel-prizes', 'stars:status', 'stars:probe', 'stars:telegram:status',
    'stars:telegram:webhook', 'queue:work', 'schedule:run', 'schedule:list', 'route:list', 'stars:lab-check', 'stars:lab-id',
], true) || preg_grep('/^--(env|database|path|schema-path|realpath)(=|$)/', $argv) && $argv[1] !== 'route:list') {
    exit(1);
}
define('LARAVEL_START', microtime(true));
define('STARS_TEST_ENTRY', true);
require __DIR__.'/vendor/autoload.php';
$app = require __DIR__.'/bootstrap/app.php';
if (! $app instanceof App\Services\Stars\Lab\Application) {
    exit(1);
}
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
try {
    $kernel->bootstrap();
} catch (Throwable $error) {
    fwrite(STDERR, 'Stars Test could not start. Check docs/Stars2.0/TEST_SERVER.md and the configuration cache.'.PHP_EOL);
    exit(1);
}
if (config('stars.lab') !== true || config('stars.bot') !== 'stars_test'
    || config('database.connections.mysql.database') !== config('stars_lab.database')) {
    exit(1);
}
$input = new Symfony\Component\Console\Input\ArgvInput;
$status = $kernel->handle($input, new Symfony\Component\Console\Output\ConsoleOutput);
$kernel->terminate($input, $status);
exit($status);
