<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

final class ClassAccess
{
    public const ABILITIES = ['stars:human:context', 'stars:human:sync'];

    public static function current(bool $lock = false): SchoolClass
    {
        $query = SchoolClass::where('bot_key', config('stars.bot'))->where('is_active', 1)
            ->where('teacher_user_id', config('stars.teacher'));
        $class = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($class && $class->bot_key === config('stars.bot') && config('stars.teacher') > 0, 403);

        return $class;
    }

    public static function teacher(Request $request, bool $lock = false): SchoolClass
    {
        abort_unless($request->hasSession() && $request->session()->get('admin_logged_in') === true && ! $request->bearerToken(), 403);
        $class = self::current($lock);
        self::checkClass($request, $class);

        return $class;
    }

    public static function extension(Request $request, bool $lock = false): SchoolClass
    {
        $class = self::current($lock);
        $owner = $request->user('sanctum');
        abort_unless($owner instanceof SchoolClass && $owner->is($class) && $request->bearerToken(), 403);
        $pat = $owner->currentAccessToken();
        abort_unless($pat instanceof PersonalAccessToken && $pat->exists, 401);
        $token = $class->tokens()->find($pat->getKey());
        abort_unless($token && ! $token->expires_at?->isPast() && $class->rows('sync_tokens')
            ->where('teacher_user_id', $class->teacher_user_id)->whereNull('revoked_at')
            ->where('sanctum_token_id', $pat->id)->exists(), 401);
        abort_unless($token->abilities === self::ABILITIES && $token->can('stars:human:'.$request->route()->getActionMethod()), 403);
        self::checkClass($request, $class);

        return $class;
    }

    private static function checkClass(Request $request, SchoolClass $class): void
    {
        abort_if($request->has('class_id') && ! in_array($request->input('class_id'), [$class->class_id, (string) $class->class_id], true), 404);
    }

    public static function rotate(Request $request): ?string
    {
        return DB::transaction(function () use ($request) {
            $class = self::teacher($request, true);
            $links = $class->rows('sync_tokens')->whereNull('revoked_at');
            $ids = (clone $links)->pluck('sanctum_token_id');
            $links->update(['revoked_at' => now('UTC'), 'sanctum_token_id' => null, 'updated_at' => now('UTC')]);
            $class->tokens()->whereIn('id', $ids)->delete();
            if ($request->isMethod('DELETE')) {
                return null;
            }
            $token = $class->createToken('Stars HUMAN', self::ABILITIES, now()->addDays(30));
            $class->rows('sync_tokens')->insert($class->fields() + [
                'teacher_user_id' => $class->teacher_user_id, 'sanctum_token_id' => $token->accessToken->id,
            ]);

            return $token->plainTextToken;
        }, 3);
    }
}
