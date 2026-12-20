<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class WheelRehearsal
{
    public function __construct(private WheelAdapter $adapter) {}

    private function key(SchoolClass $class): string
    {
        return 'stars:wheel:rehearsal:'.$class->class_id;
    }

    public function current(SchoolClass $class): ?array
    {
        return Cache::get($this->key($class));
    }

    public function update(SchoolClass $class, int $event, string $step, array $data): void
    {
        $key = $this->key($class);
        Cache::lock($key.':lock', 30)->block(3, function () use ($class, $event, $step, $data, $key) {
            $run = $this->current($class);
            if ($step === 'start') {
                abort_if($run, 409);
                $student = $class->activeStudents()->find($data['student_id']) ?? abort(404);
                $number = $class->rows('tickets')->where('event_id', $event)->where('student_id', $student->id)
                    ->whereIn('status', ['issued', 'current', 'next'])->min('ticket_no');
                $run = [
                    'id' => (string) Str::uuid(), 'event' => $event, 'student' => $student->id,
                    'ticket' => ['number' => $number ?? 'Т-1', 'alias' => $student->public_alias],
                    'result' => null, 'phase' => 'ready',
                ];
            } else {
                abort_unless($run && $run['event'] === $event && $run['id'] === $data['run'], 409);
                if ($step === 'finish') {
                    Cache::forget($key);

                    return;
                }
                abort_unless($class->activeStudents()->where('id', $run['student'])->exists(), 409);
                $expected = ['spin' => 'ready', 'shown' => 'spin', 'claim' => 'shown'];
                abort_unless($run['phase'] === $expected[$step], 409);
                if ($step === 'spin') {
                    try {
                        $run['result'] = $this->adapter->rehearse($class, $event, $run['student']);
                    } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                        if ($e->getMessage() !== 'wheel_empty') {
                            throw $e;
                        }
                        throw ValidationException::withMessages(['prizes' => 'Для цього учня немає доступних призів у фонді заходу.']);
                    }
                }
                $run['phase'] = $step;
            }
            abort_unless(Cache::put($key, $run, 3600), 503);
        });
    }

    public function studentView(SchoolClass $class, int $student): array
    {
        $run = $this->current($class);
        if (! $run || $run['student'] !== $student) {
            return [];
        }

        $result = in_array($run['phase'], ['shown', 'claim'], true) ? $run['result'] : [];

        return ['rehearsal' => [
            'number' => $run['ticket']['number'], 'claimed' => $run['phase'] === 'claim',
            'label' => $result['label'] ?? null,
        ] + array_intersect_key($result, ['unit' => true, 'thumbnail' => true])];
    }
}
