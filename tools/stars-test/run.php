<?php

use App\Services\Stars\Access\Activation;
use App\Services\Stars\Access\Roster;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\ExchangeService;
use App\Services\Stars\HumanSnapshot;
use App\Services\Stars\HumanSyncService;
use App\Services\Stars\LedgerService;
use App\Services\Stars\Profile;
use App\Services\Stars\SemesterService;
use App\Services\Stars\StarsClock;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (PHP_SAPI !== 'cli') {
    exit;
}
$mode = $argv[2] ?? 'browser';
$command = $argv[1] ?? 'check';
require __DIR__.'/bootstrap.php';

function teacher(array $fields = []): Request
{
    $request = Request::create('https://localhost/stars/admin', 'POST', $fields + ['action_key' => (string) Str::uuid()]);
    $request->setLaravelSession(app('session')->driver());
    $request->session()->put('admin_logged_in', true);

    return $request;
}

if ($reset) {
    if (Artisan::call('migrate', ['--no-interaction' => true]) !== 0) {
        throw new RuntimeException(Artisan::output());
    }
    DB::transaction(function () use ($mode) {
        $class = ClassAccess::current(true);
        $class->name = 'Тест · Stars';
        $class->code = 'SANDBOX';
        $class->save();
        $class->rows('semesters')->update(['starts_at' => StarsClock::now()->subDays(30)]);
        $fields = ['full_name', 'display_name', 'public_alias', 'activation_code', 'courses'];
        $request = teacher(['columns' => array_combine($fields, $fields), 'preview' => 1]);
        $request->files->set('file', new UploadedFile(__DIR__.'/test_user.json', 'test_user.json', 'application/json', null, true));
        $roster = app(Roster::class);
        $input = HumanSnapshot::read($request);
        $preview = $roster->import($request, $input);
        $request->merge(['preview' => 0, 'proof' => $preview['proof']]);
        $roster->import($request, $input);

        $class->refresh();
        $term = $class->term();
        $ids = $class->activeStudents()->orderBy('id')->pluck('id')->all();
        $packet = [
            'schema' => 1, 'run_uuid' => (string) Str::uuid(), 'class_id' => $class->class_id,
            'year_start' => $term->year_start, 'term_no' => $term->term_no,
            'roster_version' => $class->roster_version, 'config_version' => $term->config_version,
            'base_version' => $term->sync_version,
        ];
        foreach ($ids as $index => $id) {
            $packet['students'][] = ['student_id' => $id, 'courses' => [[
                'course_code' => 'ALG', 'subgroup' => '', 'marks' => $index ? [7, 9, 10] : [8, 9, 10, 11, 12],
            ]]];
        }
        $sync = app(HumanSyncService::class);
        $request = Request::create('https://localhost/stars/admin/human/file', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($packet, JSON_THROW_ON_ERROR));
        $request->setLaravelSession(teacher()->session());
        $sync->sync($request);
        $sync->publish(teacher(), $class->rows('human_runs')->sole()->id);
        foreach ($ids as $id) {
            Profile::initialize($class, $id);
        }
        foreach ([150 => 'За командний проєкт', 250 => 'За участь у вікторині'] as $target => $note) {
            $amount = $target - $class->activeStudents()->find($ids[0])->balance;
            app(LedgerService::class)->grant(teacher(['students' => [$ids[0]], 'amount' => $amount, 'note' => $note, 'confirmed' => true]));
        }
        $now = StarsClock::now()->tz(StarsClock::kyiv());
        $window = $class->rows('exchanges')->sole();
        app(ExchangeService::class)->save(teacher([
            'name' => 'Тестове колесо', 'status' => 'scheduled', 'version' => $window->version,
            'ticket_price' => 30, 'opens_at' => $now->subDay()->setTime(12, 0)->format('Y-m-d\TH:i'),
            'closes_at' => $now->addDays(14)->setTime(16, 0)->format('Y-m-d\TH:i'),
        ]), $window->event_id);
        if ($mode === 'browser') {
            foreach ($input['students'] as $index => $row) {
                app(Activation::class)->process(100 + $index, 900001 + $index, $row['activation_code']);
            }
        }
    });
}

$class = ClassAccess::current();
$student = $class->activeStudents()->oldest('id')->first() ?? throw new RuntimeException("Missing student");
$balance = SemesterService::balance($class, $student);
$report = $balance + [
    'students' => $class->activeStudents()->count(),
    'marks' => $class->rows('human_grades')->whereIn('revision_id', $class->rows('human_revisions')->where('student_id', $student->id)->select('id'))->count(),
    'credits' => $class->rows('transactions')->where('student_id', $student->id)->where('delta', '>', 0)->count(),
    'items' => $class->rows('inventory')->where('student_id', $student->id)->count(),
    'activated' => (bool) $student->activated_at,
];
if ($reset) {
    if (array_values($report) !== [250, 250, 2, 5, 3, 12, $mode === 'browser']) {
        throw new RuntimeException(json_encode($report));
    }
    if (file_put_contents($state, json_encode(['key' => $key]), LOCK_EX) === false) {
        throw new RuntimeException('Cannot activate the new dataset.');
    }
}
echo $mode.' '.json_encode($report).PHP_EOL;
if ($mode === 'browser' && in_array($command, ['serve', 'link', 'reset'], true)) {
    $url = "http://127.0.0.1:8787/#".hash_hmac('sha256', 'preview', $key);
    if ($reset) {
        file_put_contents("$dir/open.html", '<!doctype html><meta charset="utf-8"><meta name="referrer" content="no-referrer"><a href="'.$url.'">Відкрити Stars 2.0</a>');
    }
    if ($command !== 'reset') {
        echo $url.PHP_EOL;
    }
}
if ($command === 'serve') {
    $port = $mode === 'browser' ? 8787 : 8788;
    passthru(escapeshellarg(PHP_BINARY)." -d extension=pdo_sqlite -d display_errors=0 -S 127.0.0.1:$port -t public tools/stars-test/router.php", $status);
    exit($status);
}
if ($mode === 'telegram' && in_array($command, ['dry-run', 'apply', 'worker', 'tick'], true)) {
    $args = match ($command) {
        'worker' => ['queue:work', 'stars', '--queue=stars', '--tries=1', '--sleep=1'],
        'tick' => ['schedule:run'],
        default => ['stars:telegram:webhook', '--'.$command],
    };
    exit($app->make(Illuminate\Contracts\Console\Kernel::class)->handle(
        new Symfony\Component\Console\Input\ArgvInput(['artisan', ...$args]), new Symfony\Component\Console\Output\ConsoleOutput()
    ));
}
