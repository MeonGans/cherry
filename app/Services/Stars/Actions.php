<?php

namespace App\Services\Stars;

use App\Services\Stars\Access\MiniSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class Actions
{
    public static function hash(array $data): string
    {
        return hash('sha256', json_encode(self::canonical($data), JSON_THROW_ON_ERROR), true);
    }

    private static function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::canonical($value);
            }
        }

        return $data;
    }

    // The caller holds the class lock.
    public static function system(\App\Models\Stars\SchoolClass $class, string $operation, string $key): int
    {
        $identity = ['actor_kind' => 'system', 'actor_key' => 'stars', 'operation' => $operation, 'request_key' => hash('sha256', $key, true)];
        $now = StarsClock::now();

        return $class->rows('actions')->where($identity)->value('id') ??
            $class->rows('actions')->insertGetId($identity + ['class_id' => $class->class_id, 'payload_hash' => self::hash([$key]),
                'performed_at' => $now, 'created_at' => $now, 'result_json' => '{}']);
    }

    public static function run(Request $request, string $operation, array $data, callable $apply): array
    {
        $sync = $operation === 'human.sync';
        $key = $sync ? $data['run_uuid'] : $request->header('Idempotency-Key', $request->input('action_key'));
        abort_unless(is_string($key) && strlen(trim($key)) > 0 && strlen($key) <= 128, 422);
        $digest = self::hash($data);

        return DB::transaction(function () use ($request, $operation, $key, $digest, $apply, $sync) {
            $extension = $request->routeIs('stars.human.sync');
            $mini = $request->routeIs('stars.buy', 'stars.mini.*');
            $class = match (true) {
                $mini => ClassAccess::current(true),
                $extension => ClassAccess::extension($request, true),
                default => ClassAccess::teacher($request, true),
            };
            $owner = $mini ? app(MiniSession::class)->owner($request, $class) : null;
            if ($mini) {
                abort_if(StarsClock::resume(), 503);
                abort_if(SemesterService::drawing($class, $owner->id), 409);
            }
            $identity = [
                'actor_kind' => $mini ? 'student' : ($extension ? 'extension' : 'admin'),
                'actor_key' => (string) ($owner->id ?? $class->teacher_user_id),
                'operation' => $operation, 'request_key' => hash('sha256', $key, true),
            ];
            $prior = $class->rows('actions')->where($identity)->first();
            if (! $prior && $sync) {
                // The same run may also arrive through the fallback file upload.
                $id = $class->rows('human_runs')->where('run_uuid', $key)->value('action_id');
                $prior = $id ? $class->rows('actions')->find($id) : null;
            }
            if ($prior) {
                abort_unless(hash_equals($prior->payload_hash, $digest), 409);

                return json_decode($prior->result_json, true, flags: JSON_THROW_ON_ERROR);
            }
            $now = StarsClock::now();
            $action = $class->rows('actions')->insertGetId($identity + [
                'class_id' => $class->class_id, 'payload_hash' => $digest, 'performed_at' => $now, 'created_at' => $now,
            ]);
            $result = $apply($class, $action, $digest, $owner);
            if ($mini) {
                abort_if(StarsClock::resume(), 503);
            }
            Scheduling\Outbox::collect($class, $action);
            $class->rows('actions')->where('id', $action)->update(['result_json' => json_encode($result, JSON_THROW_ON_ERROR)]);

            return $result;
        }, 3);
    }
}
