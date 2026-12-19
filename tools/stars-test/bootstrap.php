<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;

if (! in_array(PHP_SAPI, ['cli', 'cli-server'], true)) {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
chdir($root);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$dir = $root.'/storage/stars-test';
if (! in_array($mode, ['browser', 'telegram'], true) || $app->configurationIsCached() || is_file($app->getCachedRoutesPath())) {
    throw new RuntimeException('Use browser or telegram in a local checkout without cached config/routes.');
}
$state = "$dir/$mode.json";
$reset = PHP_SAPI === 'cli' && ($argv[1] ?? '') === 'reset';
if (! $reset && ! is_file($state)) {
    throw new RuntimeException("Run reset $mode first.");
}
$key = $reset ? bin2hex(random_bytes(32)) : json_decode(file_get_contents($state), true, flags: JSON_THROW_ON_ERROR)['key'];
if (! preg_match('/^[a-f0-9]{64}$/D', $key)) {
    throw new RuntimeException('Invalid local state.');
}
$db = "$dir/$mode-".substr(hash('sha256', $key), 0, 16).'.sqlite';
$telegram = [];
if ($mode === 'telegram' && ! $reset && (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== 'check')) {
    if (! is_file("$dir/bot.json")) {
        throw new RuntimeException('Create storage/stars-test/bot.json for a separate test bot.');
    }
    $telegram = json_decode(file_get_contents("$dir/bot.json"), true, flags: JSON_THROW_ON_ERROR);
    if (! preg_match('~^https://[a-z0-9.-]+$~D', $telegram['url'] ?? '')
        || in_array($telegram['url'], ['https://cherry.camp', 'https://run.cherry.camp'], true)
        || ! preg_match('/^\d+:[A-Za-z0-9_-]+$/D', $telegram['token'] ?? '')
        || ! preg_match('/^[a-zA-Z0-9_]{1,32}$/D', $telegram['username'] ?? '')
        || ! is_int($telegram['user_id'] ?? null) || $telegram['user_id'] <= 0) {
        throw new RuntimeException('Invalid test bot configuration.');
    }
}

$app->afterBootstrapping(LoadConfiguration::class, function ($app) use ($dir, $db, $mode, $key, $reset, $telegram) {
    if ($app->configurationIsCached() || is_file($app->getCachedRoutesPath()) || ! $app->environment('local', 'testing') || ! in_array(config('app.env'), ['local', 'testing'], true)) {
        throw new RuntimeException('Local/testing only.');
    }
    if ($telegram && explode(':', $telegram['token'])[0] === explode(':', (string) config('stars.token'))[0]) {
        throw new RuntimeException('Use a separate test bot.');
    }
    if ($reset) {
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        fclose(fopen($db, 'xb'));
    }
    if (! is_file($db) || is_link($db) || ! extension_loaded('pdo_sqlite')) {
        throw new RuntimeException('Missing isolated SQLite database or pdo_sqlite.');
    }
    $derive = fn ($purpose) => hash_hmac('sha256', $purpose, $key);
    $sqlite = ['driver' => 'sqlite', 'database' => $db, 'prefix' => '', 'foreign_key_constraints' => true];
    config([
        'database.default' => 'sqlite', 'database.connections' => ['sqlite' => $sqlite],
        'app.url' => $telegram['url'] ?? 'http://127.0.0.1:8787', 'app.debug' => false,
        'app.key' => 'base64:'.base64_encode(hex2bin($derive('application'))),
        'logging.default' => 'single', 'logging.channels.single.path' => $db.'.log',
        'cache.default' => 'file', 'cache.stores.file.path' => $db.'.cache',
        'session.driver' => 'array', 'queue.default' => 'sync', 'queue.failed.driver' => 'null',
        'stars.enabled' => true, 'stars.students' => true, 'stars.teacher' => 1,
        'stars.bot' => "sandbox-$mode", 'stars.expected_students' => 2,
        'stars.activation' => $derive('activation'), 'stars.outbound' => (bool) $telegram,
        'stars.token' => $telegram['token'] ?? $derive('synthetic'),
        'stars.username' => $telegram['username'] ?? null, 'stars.webhook' => $derive('webhook'),
    ]);
});

$app->make(Kernel::class)->bootstrap();
if (DB::connection()->getDriverName() !== 'sqlite' || realpath(DB::connection()->getDatabaseName()) !== realpath($db)) {
    throw new RuntimeException('Wrong database.');
}
