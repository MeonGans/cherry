<?php

namespace App\Services\Stars\Lab;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Actions;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\LedgerService;
use App\Services\Stars\Scheduling\Outbox;
use App\Services\Stars\SemesterService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

final class Mirror
{
    private const FIELDS = ['year_start', 'term_no', 'base', 'progress', 'streak', 'streak_diff', 'total'];

    public function __construct(private LedgerService $ledger) {}

    // Only this projection leaves the source. No IDs of pupils, marks, course names or notes.
    public static function project(object $tx): array
    {
        $detail = json_decode($tx->detail_json, true, flags: JSON_THROW_ON_ERROR);
        $summary = array_intersect_key($detail, array_flip(self::FIELDS));
        $summary['progress_diff'] = array_sum(array_column($detail['subjects'] ?? [], 'progress_diff'));
        $summary = array_map('intval', $summary);

        return ['event' => hash_hmac('sha256', 'stars/tx/'.$tx->id, config('stars.mirror_secret')),
            'kind' => $tx->kind, 'delta' => $tx->delta, 'summary' => $summary];
    }

    // Run as a separate scheduled command. No mirror IO in a HUMAN transaction.
    public function send(bool $initialize): int
    {
        $secret = config('stars.mirror_secret');
        $id = config('stars.mirror_student');
        abort_unless(app()->isProduction() && ! config('stars.lab') && config('stars.enabled')
            && config('app.url') === 'https://'.Environment::HOST && $id > 0 && strlen((string) $secret) >= 32, 403);

        return Cache::lock('stars.mirror.export', 120)->block(2, function () use ($id, $secret, $initialize) {
            $class = ClassAccess::current();
            abort_unless($class->activeStudents()->find($id), 404);
            $path = storage_path('app/stars-mirror.json');
            $stream = hash('sha256', $class->class_id.'/'.$id.'/'.(int) config('stars.mirror_manual'));
            $rows = $class->rows('transactions')->where('student_id', $id)
                ->whereIn('kind', config('stars.mirror_manual') ? ['human', 'human_adjust', 'manual'] : ['human', 'human_adjust']);
            $save = fn ($cursor) => File::replace($path, json_encode(compact('cursor') + ['stream' => $stream], JSON_THROW_ON_ERROR));
            if ($initialize) {
                $save((int) $rows->max('id'));

                return 0;
            }
            $state = is_file($path) ? json_decode(File::get($path), true) : null;
            if (($state['stream'] ?? null) !== $stream || ! is_int($state['cursor'] ?? null)) {
                throw new \RuntimeException('Select the source and run stars:mirror --start first.');
            }
            $pending = $rows->where('id', '>', $state['cursor'])->orderBy('id')->limit(10)->get();
            foreach ($pending as $tx) {
                $body = json_encode(self::project($tx), JSON_THROW_ON_ERROR);
                $time = (string) time();
                $response = Http::withoutRedirecting()->connectTimeout(3)->timeout(8)->withHeaders([
                    'X-Stars-Time' => $time, 'X-Stars-Signature' => hash_hmac('sha256', $time.'.'.$body, $secret),
                ])->withBody($body, 'application/json')->post('https://'.Environment::HOST.'/stars-test/lab/mirror');
                if (! $response->ok() || $response->json('accepted') !== true) {
                    throw new \RuntimeException('Stars Test did not confirm delivery. Cursor retained.');
                }
                $save($tx->id);
            }

            return $pending->count();
        });
    }

    public function receive(Request $request): array
    {
        abort_unless(config('stars.lab'), 404);
        $secret = config('stars.mirror_secret');
        $time = $request->header('X-Stars-Time', '');
        $body = $request->getContent();
        abort_unless(strlen((string) $secret) >= 32 && $request->isJson() && strlen($body) <= 2048
            && ctype_digit($time) && abs(time() - (int) $time) <= 180
            && hash_equals(hash_hmac('sha256', $time.'.'.$body, $secret), $request->header('X-Stars-Signature', '')), 403);
        $data = validator($request->json()->all(), [
            'event' => 'required|regex:/^[a-f0-9]{64}$/D', 'kind' => 'required|in:human,human_adjust,manual',
            'delta' => 'required|integer|not_in:0|between:-1000000,1000000',
            'summary' => 'present|array:'.implode(',', self::FIELDS).',progress_diff',
            'summary.*' => 'integer|between:-1000000,1000000',
        ])->validate();
        abort_if($data['kind'] === 'manual' && ! config('stars.mirror_manual'), 403);
        DB::transaction(function () use ($data) {
            $class = ClassAccess::current(true);
            $student = $class->activeStudents()->orderBy('id')->lockForUpdate()->first() ?? abort(409);
            $action = Actions::system($class, 'lab.mirror', $data['event']);
            if (! $class->rows('transactions')->where('action_id', $action)->exists()) {
                $this->credit($class, $student, $action, $data['kind'], $data['delta'], $data['summary']);
                Outbox::collect($class, $action);
            }
        }, 3);

        return ['accepted' => true];
    }

    public function credit(SchoolClass $class, object $student, int $action, string $kind, int $delta, array $summary): void
    {
        abort_unless(config('stars.lab'), 404);
        $period = SemesterService::current($class, true);
        if ($kind === 'manual') {
            $this->ledger->post($class, $action, $period, $student, $kind, $delta, ['version' => 1], 'TEST · вручну');

            return;
        }
        $origin = $class->rows('transactions')->where('student_id', $student->id)
            ->whereIn('kind', ['human', 'human_adjust'])->latest('id')->value('id');
        $detail = $summary + ['year_start' => 2026, 'term_no' => 1, 'base' => $delta, 'total' => $delta,
            'progress' => 0, 'progress_diff' => 0, 'streak' => 0, 'streak_diff' => 0];
        $detail += ['version' => 1, 'revision_id' => 'lab-'.$action, 'excluded' => [], 'subjects' => [[
            'title' => 'Навчання · TEST', 'marks' => [], 'previous_marks' => [], 'correction' => $kind === 'human_adjust',
            'base_diff' => $delta - $detail['progress_diff'] - $detail['streak_diff'], 'progress_diff' => $detail['progress_diff'],
        ]]];
        $this->ledger->post($class, $action, $period, $student, $kind, $delta, $detail, null, $origin);
    }
}
