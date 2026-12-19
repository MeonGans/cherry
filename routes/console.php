<?php

use App\Services\Stars\TelegramWebhook;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('stars:lab-id', function (TelegramWebhook $telegram) {
    try {
        $id = $telegram->identifyTester(function ($username, $challenge) {
            $this->line("Відкрийте @$username і надішліть у приватний чат окремим повідомленням $challenge");

            return $this->confirm('Підтвердити отримання оновлень до цього повідомлення на новому боті?');
        });
        $this->line("STARS_LAB_TELEGRAM_ID=$id");
    } catch (DomainException $e) {
        $this->error($e->getMessage());

        return 1;
    }
});

Artisan::command('stars:lab-check', function () {
    if (! config('stars.lab')) {
        $this->error('Use php stars-test.php stars:lab-check');

        return 1;
    }
    $db = Illuminate\Support\Facades\DB::selectOne('SELECT DATABASE() AS db_name')->db_name;
    if ($db !== config('stars_lab.database')) {
        throw new RuntimeException('Wrong test database.');
    }
    $schema = Illuminate\Support\Facades\Schema::class;
    if ($schema::hasTable('stars_classes') && Illuminate\Support\Facades\DB::table('stars_classes')
        ->where('bot_key', '<>', 'stars_test')->exists()) {
        throw new RuntimeException('Unexpected non-test class.');
    }
    foreach (['cache', 'sessions'] as $dir) {
        Illuminate\Support\Facades\File::ensureDirectoryExists(storage_path('framework/stars-test/'.$dir), 0700);
    }
    $this->info("TEST · $db · @".config('stars.username').' · '.route('stars.app'));
});

Artisan::command('stars:mirror {--start}', function (\App\Services\Stars\Lab\Mirror $mirror) {
    $count = $mirror->send($this->option('start'));
    $this->info($this->option('start') ? 'Mirror initialized for future entries.' : "Delivered: $count");
});

Artisan::command('stars:probe', function () {
    $id = (string) Illuminate\Support\Str::uuid();
    App\Jobs\StarsProbe::dispatch($id)->onConnection('stars')->onQueue('stars')->afterCommit();
    $this->line($id);
});

Artisan::command('stars:status', function () {
    $class = App\Services\Stars\ClassAccess::current();
    $this->line(json_encode([
        'connection' => 'stars', 'queue' => 'stars', 'pending' => Illuminate\Support\Facades\Queue::connection('stars')->size('stars'),
        'failed_jobs' => Illuminate\Support\Facades\DB::table('failed_jobs')->where(['connection' => 'stars', 'queue' => 'stars'])->count(),
        'outbox' => $class->rows('outbox')->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        'last_tick' => Illuminate\Support\Facades\Cache::get('stars.tick'),
        'last_probe' => Illuminate\Support\Facades\Cache::get('stars.probe'),
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
});

Artisan::command('stars:catalog', function () {
    Illuminate\Support\Facades\DB::transaction(fn () => App\Services\Stars\Catalog::seed(App\Services\Stars\ClassAccess::current(true)));
    $this->info('Stars catalog OK');
});

Artisan::command('stars:telegram:status', function (TelegramWebhook $telegram) {
    try {
        $this->line(json_encode($telegram->inspect(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    } catch (DomainException $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Inspect the Stars bot and webhook without printing private URLs');

Artisan::command('stars:telegram:webhook {--dry-run} {--apply}', function (TelegramWebhook $telegram) {
    if ($this->option('dry-run') === $this->option('apply')) {
        $this->error('Виберіть лише один режим --dry-run або --apply.');

        return 1;
    }
    try {
        if ($this->option('dry-run')) {
            $this->line(json_encode($telegram->inspect(true), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

            return 0;
        }
        $telegram->register(fn ($s) => $this->confirm("{$s['environment']} · @{$s['username']} → {$s['target']}?"));
        $this->info('Webhook підтверджено.');
    } catch (DomainException $e) {
        $this->error($e->getMessage());

        return 1;
    }
})->purpose('Check or interactively register the Stars webhook');
