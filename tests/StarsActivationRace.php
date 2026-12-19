<?php

// Standalone integration check. Two PHP processes must reach InnoDB before the barrier opens.
use App\Services\Stars\Access\Activation;
use App\Services\Stars\Access\Roster;
use App\Services\Stars\ClassAccess;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! app()->environment('testing') || ! getenv('STARS_TEST_PASSWORD') || getenv('STARS_TEST_MYSQL') !== '1') {
    throw new RuntimeException('This test requires an isolated MySQL instance.');
}
config(['database.default' => 'race', 'database.connections.race' => [
    'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 33761, 'database' => 'stars_isolated',
    'username' => 'root', 'password' => getenv('STARS_TEST_PASSWORD'), 'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
], 'stars.bot' => '7g', 'stars.teacher' => 1, 'stars.students' => true, 'stars.outbound' => false, 'cache.default' => 'array']);
Http::preventStrayRequests();
if (isset($argv[1])) {
    [$key, $code] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    config(['stars.activation' => $key]);
    $id = (int) $argv[1];
    $result = app(Activation::class)->process($id, $id, $code);
    echo $result[2];
    exit;
}

$key = bin2hex(random_bytes(32));
$code = bin2hex(random_bytes(24));
config(['stars.activation' => $key]);
$class = ClassAccess::current();
if ($class->rows('students')->exists() || $class->rows('bot_updates')->exists()) {
    throw new RuntimeException('Expected a clean Stars test class.');
}
$fields = $class->fields();
$id = $class->rows('students')->insertGetId($fields + [
    'full_name' => 'Synthetic Race', 'display_name' => 'Race', 'public_alias' => 'Race',
]);
$class->rows('memberships')->insert($fields + ['student_id' => $id, 'joined_at' => now('UTC')]);
$class->rows('activation_codes')->insert($fields + ['student_id' => $id, 'code_digest' => Roster::digest($code)]);

$workers = [];
try {
    DB::transaction(function () use (&$workers, $key, $code) {
        ClassAccess::current(true);
        foreach ([950001, 950002] as $account) {
            $worker = new Process([PHP_BINARY, __FILE__, (string) $account]);
            $worker->setInput(json_encode([$key, $code]));
            $worker->start();
            $workers[] = $worker;
        }
        $until = microtime(true) + 15;
        do {
            $waiting = DB::selectOne('SELECT COUNT(DISTINCT requesting_thread_id) AS n
                FROM performance_schema.data_lock_waits WHERE blocking_thread_id = PS_CURRENT_THREAD_ID()')->n;
            if ($waiting >= 2) {
                return;
            }
            usleep(50000);
        } while (microtime(true) < $until);
        throw new RuntimeException('Both workers must be blocked on the class row.');
    });
    $answers = [];
    foreach ($workers as $worker) {
        if ($worker->wait() !== 0) {
            throw new RuntimeException('Activation worker failed.');
        }
        $answers[] = trim($worker->getOutput());
    }
    sort($answers);
    if ($answers !== ['invalid', 'menu'] || $class->rows('bot_updates')->count() !== 2
        || $class->rows('activation_codes')->whereNotNull('used_at')->count() !== 1
        || $class->activeStudents()->whereNotNull('telegram_id')->count() !== 1) {
        throw new RuntimeException('Unexpected activation results.');
    }
    echo "PASS: two concurrent waiters, two committed updates, one binding, one used code.\n";
} finally {
    foreach ($workers as $worker) {
        if ($worker->isRunning()) {
            $worker->stop();
        }
    }
    $class->rows('bot_updates')->whereIn('update_id', [950001, 950002])->delete();
    foreach (['activation_codes', 'memberships'] as $table) {
        $class->rows($table)->where('student_id', $id)->delete();
    }
    $class->rows('students')->where('id', $id)->delete();
}
