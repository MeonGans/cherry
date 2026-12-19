<?php

namespace App\Services\Stars\Access;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\InitDataVerifier;
use App\Services\Stars\StarsClock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MiniSession
{
    public function __construct(private InitDataVerifier $verifier)
    {
    }

    public function issue(Request $request): array
    {
        $raw = json_decode($request->getContent(), true)['initData'] ?? null;
        $this->verifier->verify($raw);

        return DB::transaction(function () use ($raw) {
            $class = ClassAccess::current(true);
            [$telegram, $hash] = $this->verifier->verify($raw);
            abort_unless(\App\Services\Stars\Lab\Environment::allows($telegram), 403);
            $student = $class->activeStudents()->where('telegram_id', $telegram)->lockForUpdate()->first();
            abort_unless($student && $student->activated_at, 403);
            abort_if($class->rows('mini_sessions')->where('init_hash', $hash)->exists(), 401);
            abort_if(StarsClock::resume(), 503);
            \App\Services\Stars\Profile::initialize($class, $student->id);
            abort_if(StarsClock::resume(), 503);
            $token = bin2hex(random_bytes(32));
            $class->rows('mini_sessions')->insert($class->fields() + [
                'student_id' => $student->id, 'auth_version' => $student->auth_version,
                'init_hash' => $hash, 'token_hash' => hash('sha256', $token, true), 'expires_at' => now('UTC')->addHour(),
            ]);

            return ['token' => $token];
        }, 3);
    }

    public function owner(Request $request, SchoolClass $class): object
    {
        $token = $request->bearerToken();
        abort_unless($token && preg_match('/\A[0-9a-f]{64}\z/', $token), 401);
        $session = $class->rows('mini_sessions')->where('token_hash', hash('sha256', $token, true))
            ->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))->first();
        abort_unless($session, 401);
        $student = $class->activeStudents()->where('auth_version', $session->auth_version)
            ->whereNotNull('telegram_id')->find($session->student_id);
        abort_unless($student, 401);
        abort_unless(\App\Services\Stars\Lab\Environment::allows($student->telegram_id), 403);
        abort_if($request->has('student_id') || $request->has('class_id'), 404);

        return $student;
    }
}
