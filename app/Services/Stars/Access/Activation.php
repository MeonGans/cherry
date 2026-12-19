<?php

namespace App\Services\Stars\Access;

use App\Services\Stars\ClassAccess;
use App\Services\Stars\StarsClock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

final class Activation
{
    public function process(int $update, int $telegram, string $text): ?array
    {
        $result = DB::transaction(function () use ($update, $telegram, $text) {
            $class = ClassAccess::current(true);
            if ($class->rows('bot_updates')->where('update_id', $update)->exists()) {
                return null;
            }
            $now = StarsClock::now();
            $class->rows('bot_updates')->insert([
                'class_id' => $class->class_id, 'update_id' => $update, 'created_at' => $now, 'processed_at' => $now,
            ]);
            // Acknowledge closed-window messages once. A retry must never activate a code later.
            if (! config('stars.students')) {
                return null;
            }
            $student = $class->activeStudents()->where('telegram_id', $telegram)->first();
            if ($student) {
                return [$class, $student, match ($text) {
                    '/start' => 'start',
                    'Мій баланс' => 'balance',
                    default => 'menu',
                }];
            }
            if ($text === '/start') {
                return [$class, null, 'start'];
            }
            $bot = 'stars:activate:'.$class->class_id;
            $account = $bot.':'.hash('sha256', (string) $telegram);
            foreach ([$account => 5, $bot => 100] as $key => $limit) {
                if (RateLimiter::tooManyAttempts($key, $limit)) {
                    // Commit update_id before replying 429 so a retry cannot bypass the limit.
                    return false;
                }
                RateLimiter::hit($key, 60);
            }
            $invalid = [$class, null, 'invalid'];
            $code = $class->rows('activation_codes')->where('code_digest', Roster::digest($text))
                ->whereNull('used_at')->whereNull('revoked_at')
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))->lockForUpdate()->first();
            if (! $code || (config('stars.lab') && $code->student_id !== $class->activeStudents()->min('id'))
                || DB::table('stars_students')->where('telegram_id', $telegram)->exists()) {
                return $invalid;
            }
            $student = $class->activeStudents()->whereNull('telegram_id')->lockForUpdate()->find($code->student_id);
            if (! $student) {
                return $invalid;
            }
            $class->rows('students')->where('id', $student->id)->update([
                'telegram_id' => $telegram, 'activated_at' => $now, 'updated_at' => $now,
            ]);
            $class->rows('activation_codes')->where('id', $code->id)->update(['used_at' => $now, 'updated_at' => $now]);
            \App\Services\Stars\Scheduling\Outbox::collect($class, null, $student->id);

            return [$class, $student, 'menu'];
        }, 3);
        abort_if($result === false, 429);

        return $result;
    }
}
