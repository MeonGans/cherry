<?php

namespace App\Services\Stars\Access;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Actions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class Roster
{
    public static function digest(string $code): string
    {
        $secret = config('stars.activation');
        abort_unless(is_string($secret) && $secret !== '', 503);

        return hash_hmac('sha256', $code, $secret, true);
    }

    public function import(Request $request, array $input): array
    {
        abort_unless(is_array($input['students'] ?? null) && array_is_list($input['students'])
            && count($input['students']) === config('stars.expected_students')
            && is_array($input['courses'] ?? null) && array_is_list($input['courses']) && count($input['courses']) <= 80, 422);
        Validator::make(['file' => $input], [
            'file' => 'array:courses,students',
            'file.courses' => 'required|array|min:1|max:80',
            'file.courses.*' => 'required|array:course_code,subject_key,title,is_enabled',
            'file.courses.*.course_code' => 'required|string|max:96|distinct:ignore_case',
            'file.courses.*.subject_key' => 'required|string|max:64|distinct:ignore_case',
            'file.courses.*.title' => 'required|string|max:160',
            'file.courses.*.is_enabled' => 'required|boolean',
            'file.students' => 'required|array|min:1|max:100',
            'file.students.*' => 'required|array:full_name,display_name,activation_code,courses',
            'file.students.*.full_name' => 'required|string|max:190',
            'file.students.*.display_name' => 'required|string|max:80',
            'file.students.*.activation_code' => 'required|string|max:128|distinct:strict',
            'file.students.*.courses' => 'required|array|min:1|max:80',
        ])->validate();
        $courses = collect($input['courses'])->map(function ($course) {
            if (preg_match('/здоров[’ʼ\']я,\s*безпека та добробут/iu', $course['title'])) {
                $course['is_enabled'] = false;
            }

            return $course;
        })->keyBy('course_code');
        $names = [];
        $rows = [];
        foreach ($input['students'] as $s) {
            $name = mb_strtolower(preg_replace('/\s+/u', ' ', trim($s['full_name'])));
            abort_if(isset($names[$name]) || trim($s['activation_code']) !== $s['activation_code'] || $s['activation_code'] === '/start', 422);
            $names[$name] = true;
            $enabled = false;
            foreach ($s['courses'] as $code => $group) {
                abort_unless($courses->has($code) && is_string($group) && mb_strlen($group) <= 64, 422);
                $enabled = $enabled || $courses[$code]['is_enabled'];
            }
            abort_unless($enabled, 422);
            $s['digest'] = bin2hex(self::digest($s['activation_code']));
            unset($s['activation_code']);
            $rows[] = $s;
        }

        return Actions::run($request, 'students.import', [$courses->all(), $rows], function (SchoolClass $class) use ($courses, $rows) {
            // First roster only. Refuse to recreate identities, even with a new request key.
            abort_if($class->rows('students')->exists(), 409);
            abort_if(DB::table('stars_activation_codes')->whereIn('code_digest',
                array_map('hex2bin', array_column($rows, 'digest')))->exists(), 409);
            $base = $class->fields();
            $term = $class->term();
            $ids = [];
            foreach ($courses as $code => $course) {
                $ids[$code] = $class->rows('human_courses')->insertGetId($base + ['term_id' => $term->id] + $course);
            }
            foreach ($rows as $i => $row) {
                $id = $class->rows('students')->insertGetId($base + [
                    'full_name' => $row['full_name'], 'display_name' => $row['display_name'], 'public_alias' => 'Зірка '.($i + 1),
                ]);
                $student = $base + ['student_id' => $id];
                $class->rows('memberships')->insert($student + ['joined_at' => now('UTC')]);
                $class->rows('activation_codes')->insert($student + ['code_digest' => hex2bin($row['digest'])]);
                $roster = [];
                foreach ($row['courses'] as $code => $subgroup) {
                    $roster[] = $student + ['term_id' => $term->id, 'course_id' => $ids[$code], 'subgroup' => $subgroup];
                }
                $class->rows('human_roster')->insert($roster);
            }
            $class->increment('roster_version');
            $class->rows('human_terms')->where('id', $term->id)->increment('config_version');

            return ['imported' => count($rows)];
        });
    }

    public function rebind(Request $request, int $student): array
    {
        $data = $request->validate(['activation_code' => 'required|string|max:128', 'confirmed' => 'accepted']);
        $digest = self::digest($data['activation_code']);

        return Actions::run($request, 'students.rebind', [$student, bin2hex($digest)], function (SchoolClass $class) use ($student, $digest) {
            abort_unless($class->activeStudents()->lockForUpdate()->find($student), 404);
            abort_if(DB::table('stars_activation_codes')->where('code_digest', $digest)->exists(), 409);
            $now = now('UTC');
            $class->rows('students')->where('id', $student)->increment('auth_version', 1, [
                'telegram_id' => null, 'activated_at' => null, 'updated_at' => $now,
            ]);
            foreach (['mini_sessions', 'activation_codes'] as $table) {
                $class->rows($table)->where('student_id', $student)->whereNull('revoked_at')
                    ->update(['revoked_at' => $now, 'updated_at' => $now]);
            }
            $class->rows('activation_codes')->insert($class->fields() + ['student_id' => $student, 'code_digest' => $digest]);

            return ['student_id' => $student, 'status' => 'unlinked'];
        });
    }
}
