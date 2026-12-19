<?php

use App\Services\Stars\ClassAccess;
use App\Services\Stars\StarsClock;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

function deny(): never
{
    http_response_code(404);
    exit;
}

if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') {
    deny();
}

$mode = match ((int) $_SERVER['SERVER_PORT']) {
    8787 => 'browser',
    8788 => 'telegram',
    default => deny(),
};
$path = explode('?', $_SERVER['REQUEST_URI'], 2)[0];
$method = $_SERVER['REQUEST_METHOD'];
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('X-Content-Type-Options: nosniff');
if ($mode === 'browser') {
    if ($_SERVER['HTTP_HOST'] !== '127.0.0.1:8787'
        || isset($_SERVER['HTTP_X_FORWARDED_FOR']) || isset($_SERVER['HTTP_FORWARDED'])
        || ($_SERVER['HTTP_ORIGIN'] ?? 'http://127.0.0.1:8787') !== 'http://127.0.0.1:8787') {
        deny();
    }
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; form-action 'self'");
}
require __DIR__.'/bootstrap.php';
if ($mode === 'telegram' && ($_SERVER['HTTP_HOST'] !== parse_url($telegram['url'], PHP_URL_HOST)
    || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') !== 'https')) {
    deny();
}
if ($method === 'GET' && preg_match('~^/assets/stars/(?:ui/|[0-9]+/(?:avatar|frame|background|welcome)/)?([a-z0-9_-]+)\.(css|js|svg|png|webp)$~D', $path, $asset)) {
    $file = public_path(ltrim($path, '/'));
    if (! is_file($file)) {
        deny();
    }
    header('Content-Type: '.['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml',
        'png' => 'image/png', 'webp' => 'image/webp'][$asset[2]]);
    readfile($file);
    exit;
}
if ($mode === 'browser' && $path === '/') {
    if ($method === 'GET') {
        readfile(__DIR__.'/start.html');
        exit;
    }
    if ($method !== 'POST' || ! is_string($_POST['access'] ?? null)
        || ! hash_equals(hash_hmac('sha256', 'preview', $key), $_POST['access'])
        || ! in_array($_POST['student'] ?? null, ['1', '2'], true)) {
        deny();
    }
    $class = ClassAccess::current();
    $id = 900000 + (int) $_POST['student'];
    if ($class->code !== 'SANDBOX' || ! $class->activeStudents()->where('telegram_id', $id)->exists()) {
        deny();
    }
    // Only the disposable browser key signs these values. The normal verifier checks every login.
    $fields = [
        'auth_date' => StarsClock::now()->timestamp,
        'query_id' => bin2hex(random_bytes(16)),
        'user' => json_encode(['id' => $id], JSON_THROW_ON_ERROR),
    ];
    $lines = [];
    foreach ($fields as $name => $value) {
        $lines[] = "$name=$value";
    }
    $fields['hash'] = hash_hmac('sha256', implode("\n", $lines), hash_hmac('sha256', config('stars.token'), 'WebAppData', true));
    echo view('stars.mini.app', ['localInitData' => http_build_query($fields)])->render();
    exit;
}

if ($mode === 'telegram' && $method === 'POST' && $path === '/stars/bot/sandbox-telegram/webhook') {
    $payload = json_decode(file_get_contents('php://input'), true);
    if (($payload['message']['from']['id'] ?? null) !== $telegram['user_id']) {
        // Acknowledge unrelated messages without activation or reply.
        http_response_code(204);
        exit;
    }
} elseif (! ($mode === 'telegram' && $path === '/stars/app' && $method === 'GET')
    && ! preg_match('~^/stars/mini/[a-z0-9/-]+$~D', $path)) {
    deny();
}

// This gateway accepts only loopback requests. Telegram additionally requires TLS at the proxy.
$_SERVER['HTTPS'] = 'on';
$kernel = $app->make(Kernel::class);
$request = Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
