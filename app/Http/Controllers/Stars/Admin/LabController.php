<?php

namespace App\Http\Controllers\Stars\Admin;

use App\Services\Stars\Access\Roster;
use App\Services\Stars\Actions;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\Lab\NotificationSamples;
use App\Services\Stars\Lab\Scenarios;
use App\Services\Stars\Lab\Snapshots;
use App\Services\Stars\Scheduling\Outbox;
use App\Services\Stars\SemesterService;
use App\Services\Stars\StarsClock;
use App\Services\Stars\TelegramClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LabController
{
    public function messages(Request $request)
    {
        abort_unless(config('stars.lab'), 404);
        $class = ClassAccess::teacher($request);
        $photo = resource_path('stars_bot_welcome.png');

        return view('stars.admin.lab-messages', [
            'class' => $class, 'groups' => NotificationSamples::groups(), 'enabled' => NotificationSamples::enabled(),
            'photo' => is_readable($photo) ? base64_encode(file_get_contents($photo)) : null,
        ]);
    }

    public function sendSample(Request $request, TelegramClient $telegram, string $sample)
    {
        abort_unless(config('stars.lab'), 404);
        ClassAccess::teacher($request);
        $samples = array_merge(...array_values(NotificationSamples::groups()));
        [, $body] = $samples[$sample] ?? abort(404);

        // Manual previews never enter the outbox, including during quiet hours.
        if (! NotificationSamples::enabled()) {
            $result = ['status' => 'disabled'];
        } else {
            $result = $telegram->deliver(['chat_id' => config('stars.lab_chat'), 'parse_mode' => 'HTML'] + $body);
        }
        $sent = $result['status'] === 'sent';
        $message = match ($result['status']) {
            'sent' => 'Надіслано в тестовий бот.',
            'disabled' => 'Доставку вимкнено. Перевір налаштування тестового бота.',
            'ready' => 'Telegram просить зачекати ще '.$result['retry'].' с. Потім спробуй знову.',
            'unknown' => 'Telegram не підтвердив доставку. Перевір чат перед повтором.',
            default => ($result['error_code'] ?? '') === 'missing_welcome_photo'
                ? 'На сервері немає вітального зображення.'
                : 'Не вдалося надіслати приклад. Перевір, чи запущений тестовий бот у твоєму чаті.',
        };
        if ($request->expectsJson()) {
            return response()->json(compact('sent', 'message'), $sent ? 200 : 503);
        }

        $back = to_route('stars.lab.messages')->withFragment('sample-'.$sample);

        return $back->with('sampleResult', ['key' => $sample, 'sent' => $sent, 'message' => $message]);
    }

    public function index(Request $request, Snapshots $snapshots)
    {
        abort_unless(config('stars.lab'), 404);
        $class = ClassAccess::teacher($request);
        $student = $class->activeStudents()->orderBy('id')->first();
        $now = StarsClock::now()->setTimezone(StarsClock::kyiv());
        $period = SemesterService::current($class);
        $notices = DB::table('stars_notices as n')->where('n.class_id', $class->class_id)->leftJoin('stars_outbox as o', 'o.id', '=', 'n.outbox_id')
            ->latest('n.id')->limit(40)->get(['n.student_id', 'n.kind', 'n.visible_at', 'n.suppressed_at', 'o.status', 'o.error_code']);
        $game = $student ? $class->rows('firefly_games')->where('student_id', $student->id)->where('status', 'playing')->latest('id')->first() : null;

        $saves = $snapshots->listing($class);

        $deliveryUntil = Outbox::testDeliveryUntil();

        return view('stars.admin.lab', compact('class', 'student', 'now', 'period', 'notices', 'game', 'saves', 'deliveryUntil'));
    }

    public function snapshot(Request $request, Snapshots $snapshots)
    {
        abort_unless(config('stars.lab'), 404);
        ClassAccess::teacher($request);
        $data = $request->validate([
            'operation' => 'required|in:save,restore,delete',
            'name' => 'required_if:operation,save|string|max:100',
            'snapshot_id' => 'required_unless:operation,save|integer|min:1',
            'confirmed' => 'accepted_if:operation,restore,delete',
        ]);
        try {
            $snapshots->apply($request, $data);
        } catch (\DomainException $e) {
            return $request->expectsJson() ? response()->json(['message' => $e->getMessage()], 409)
                : to_route('stars.lab')->withErrors([$e->getMessage()]);
        }

        return to_route('stars.lab')->with('success', match ($data['operation']) {
            'save' => 'Стан тестового класу збережено.',
            'restore' => 'Стан класу відновлено. Онови вкладки колеса, проєктор і мініапку. Попередній стан доступний в автозбереженні.',
            'delete' => 'Збереження видалено. Поточний стан класу не змінився.',
        });
    }

    public function run(Request $request, Roster $roster, Scenarios $scenarios)
    {
        abort_unless(config('stars.lab'), 404);
        $class = ClassAccess::teacher($request);
        $data = $request->validate([
            'scenario' => 'required|string|max:20', 'balance' => 'required_if:scenario,balance|integer|between:-10000,100000',
            'mode' => 'required_if:scenario,game|in:active,combo,practice,paused',
            'level' => 'required_if:scenario,game|integer|between:1,50',
            'sequence' => 'nullable|string|regex:/^[1-9]{3,52}$/D',
            'record' => 'nullable|integer|between:0,100|not_in:1,2', 'reset_reward' => 'sometimes|boolean',
            'local' => 'required_if:scenario,time|date_format:Y-m-d\TH:i',
        ]);
        $op = $data['scenario'];
        if ($op === 'delivery_on' || $op === 'delivery_off') {
            if ($op === 'delivery_on') {
                $owner = $class->activeStudents()->orderBy('id')->first();
                if (! Outbox::enabled() || ! $owner?->activated_at || $owner->telegram_id !== config('stars.lab_chat')) {
                    return to_route('stars.lab')->withErrors(['Увімкни доставку й активуй тестового учня у своєму боті.']);
                }
                $until = now()->addMinutes(15);
                Cache::put('stars.lab.delivery_until', $until->timestamp, $until);
            } else {
                Cache::forget('stars.lab.delivery_until');
            }

            return to_route('stars.lab')->with('success', $op === 'delivery_on'
                ? 'На 15 хвилин дозволено тестову доставку в тихі години.'
                : 'Звичайний розклад сповіщень відновлено.');
        }
        if ($op === 'seed') {
            $code = Str::random(18);
            $students = [];
            foreach (range(1, 30) as $n) {
                $name = $n === 1 ? 'Стів' : "Учень $n";
                $students[] = ['full_name' => "TEST · $name", 'display_name' => $name, 'public_alias' => "Зірка $n",
                    'activation_code' => $n === 1 ? $code : Str::random(32), 'courses' => ['ALG' => 'A']];
            }
            DB::transaction(function () use ($request, $class, $roster, $students) {
                $roster->import($request, ['courses' => [['course_code' => 'ALG', 'title' => 'Алгебра',
                    'subject_key' => 'algebra', 'is_enabled' => true]], 'students' => $students]);
                $class->rows('human_terms')->update(['published_at' => StarsClock::now()]);
                $class->forceFill(['name' => 'TEST · 7-Г'])->save();
            });

            return to_route('stars.lab')->with('activation', $code);
        }
        if ($op === 'time') {
            $at = StarsClock::parseLocal($data['local']);
            abort_if($at->lt('2026-08-31 21:00:00') || $at->gt(now('UTC')->addYears(2)), 422);
            Cache::forever('stars.lab.offset', $at->timestamp - now('UTC')->timestamp);
        } elseif ($op === 'real') {
            Cache::forget('stars.lab.offset');
        } else {
            Actions::run($request, 'lab.scenario', $data, fn ($class, $action) => $scenarios->apply($class, $action, $data));
        }

        return to_route('stars.lab')->with('success', 'Тестовий стан оновлено. Онови кабінет у Telegram.');
    }
}
