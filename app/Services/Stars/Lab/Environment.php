<?php

namespace App\Services\Stars\Lab;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use RuntimeException;

final class Environment
{
    public const HOST = 'run.cherry.camp';

    public static function bootstrap(Application $app): void
    {
        $app->afterBootstrapping(LoadConfiguration::class, function ($app) {
            $config = $app['config'];
            $lab = $config->get('stars_lab');
            $primary = $config->get('database.connections.mysql');
            $name = $lab['database'] ?? '';
            $secrets = [$lab['activation'] ?? '', $lab['webhook'] ?? '', $lab['key'] ?? ''];
            if (($lab['enabled'] ?? false) !== true || $config->get('app.url') !== 'https://'.self::HOST
                || $config->get('database.default') !== 'mysql' || $primary['url']
                || ! preg_match('/^[a-zA-Z0-9_]+_stars_test$/D', $name) || ! strcasecmp($name, $primary['database'])
                || ! $lab['username'] || ! strcasecmp($lab['username'], $primary['username']) || ! $lab['password']
                || ($lab['chat'] < 1 && ! ($app->runningInConsole() && ($_SERVER['argv'][1] ?? null) === 'stars:lab-id'))
                || strlen((string) $lab['pin']) < 12
                || ! $lab['bot_username'] || ! strcasecmp($lab['bot_username'], (string) $config->get('stars.username'))
                || ! preg_match('/^[0-9]+:[a-zA-Z0-9_-]+$/D', (string) $lab['token'])
                || explode(':', $lab['token'])[0] === explode(':', (string) $config->get('stars.token'))[0]
                || min(array_map('strlen', $secrets)) < 32 || count(array_unique($secrets)) < 3
                || array_intersect($secrets, [$config->get('app.key'), $config->get('stars.activation'), $config->get('stars.webhook')])
                || ! preg_match('/^[a-f0-9]{64}$/D', $lab['key'])) {
                if (! $app->runningInConsole()) {
                    http_response_code(404);
                    exit;
                }
                throw new RuntimeException('Stars Test disabled or unsafe configuration. See docs/Stars2.0/TEST_SERVER.md.');
            }
            $dir = $app->storagePath('framework/stars-test');
            $config->set([
                'app.debug' => false, 'app.key' => 'base64:'.base64_encode(hex2bin($lab['key'])),
                'database.connections.mysql.database' => $name,
                'database.connections.mysql.username' => $lab['username'],
                'database.connections.mysql.password' => $lab['password'],
                'cache.default' => 'file', 'cache.stores.file.path' => "$dir/cache", 'cache.stores.file.lock_path' => "$dir/cache",
                'session.driver' => 'file', 'session.files' => "$dir/sessions", 'session.cookie' => 'stars_test_session',
                'session.path' => '/stars-test', 'session.domain' => null, 'session.secure' => true,
                'stars.lab' => true, 'stars.enabled' => true, 'stars.students' => true,
                'stars.outbound' => $lab['outbound'] === true, 'stars.lab_chat' => $lab['chat'], 'stars.lab_pin' => $lab['pin'],
                'stars.bot' => 'stars_test', 'stars.username' => $lab['bot_username'], 'stars.token' => $lab['token'],
                'stars.webhook' => $lab['webhook'], 'stars.activation' => $lab['activation'], 'stars.mirror_student' => 0,
            ]);
        });
    }

    public static function allows(mixed $chat): bool
    {
        return ! config('stars.lab') || (config('stars.lab_chat') > 0 && $chat === config('stars.lab_chat'));
    }
}
