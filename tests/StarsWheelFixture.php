<?php

namespace Tests;

use App\Models\Stars\SchoolClass;
use Illuminate\Support\Facades\DB;

final class StarsWheelFixture
{
    public static function mysql(): void
    {
        if (! app()->environment('testing') || ! getenv('STARS_TEST_PASSWORD') || getenv('STARS_TEST_MYSQL') !== '1') {
            throw new \RuntimeException('Use an isolated test server.');
        }
        config(['database.default' => 'wheel_test', 'database.connections.wheel_test' => [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 33761, 'database' => 'stars_isolated',
            'username' => 'root', 'password' => getenv('STARS_TEST_PASSWORD'), 'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
        ]]);
        if (DB::connection()->getDatabaseName() !== 'stars_isolated') {
            throw new \RuntimeException('Wrong database.');
        }
    }

    public static function student(SchoolClass $class, int $number): array
    {
        $fields = $class->fields();
        $id = $class->rows('students')->insertGetId($fields + [
            'full_name' => "Secret Name $number", 'display_name' => "Private $number", 'public_alias' => "Alias $number",
            'telegram_id' => 9876500 + $number, 'activated_at' => now('UTC'),
        ]);
        $class->rows('memberships')->insert($fields + ['student_id' => $id, 'joined_at' => now('UTC')]);
        $token = bin2hex(random_bytes(32));
        $class->rows('mini_sessions')->insert($fields + [
            'student_id' => $id, 'auth_version' => 1, 'token_hash' => hash('sha256', $token, true),
            'init_hash' => random_bytes(32), 'expires_at' => now('UTC')->addDays(10),
        ]);

        return [$id, $token];
    }
}
