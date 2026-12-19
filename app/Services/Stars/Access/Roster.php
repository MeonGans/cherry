<?php

namespace App\Services\Stars\Access;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Actions;
use App\Services\Stars\HumanSnapshot;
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
        if ($request->hasFile('file')) {
            $columns = $request->validate([
                'columns' => 'required|array:full_name,display_name,public_alias,activation_code,courses',
                'columns.*' => 'required|string|distinct:strict|max:100',
            ])['columns'];
            abort_unless(count($columns) === 5, 422);
            foreach ($input['students'] as $i => $record) {
                abort_unless(is_array($record), 422, 'student:'.($i + 1));
                $input['students'][$i] = array_map(fn ($key) => $record[$key] ?? null, $columns)
                    + array_intersect_key($record, ['pending_courses' => true]);
            }
        }
        $validator = Validator::make(['file' => $input], [
            'file' => 'array:courses,students',
            'file.courses' => 'required|array|min:1|max:80',
            'file.courses.*' => 'required|array:course_code,subject_key,title,is_enabled',
            'file.courses.*.course_code' => 'required|string|max:96|distinct:ignore_case',
            'file.courses.*.subject_key' => 'required|string|max:64|distinct:ignore_case',
            'file.courses.*.title' => 'required|string|max:160',
            'file.courses.*.is_enabled' => 'required|boolean',
            'file.students' => 'required|array|min:1|max:100',
            'file.students.*' => 'required|array:full_name,display_name,public_alias,activation_code,courses,pending_courses',
            'file.students.*.public_alias' => 'sometimes|required|string|max:80|distinct:ignore_case',
            'file.students.*.full_name' => 'required|string|max:190',
            'file.students.*.display_name' => 'required|string|max:80',
            'file.students.*.activation_code' => 'required|string|max:128|distinct:strict',
            'file.students.*.pending_courses' => 'sometimes|array|max:80',
            'file.students.*.courses' => 'required|array|min:1|max:80',
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->keys() as $field) {
                if (preg_match('/^file\.students\.(\d+)/', $field, $match)) {
                    abort(422, 'student:'.($match[1] + 1));
                }
            }
            abort(422);
        }
        $courses = collect($input['courses'])->map(function ($course) {
            if (preg_match('/здоров[’ʼ\']я,\s*безпека та добробут/iu', $course['title'])) {
                $course['is_enabled'] = false;
            }

            return $course;
        })->keyBy('course_code');
        $names = [];
        $rows = [];
        $aliases = [];
        foreach ($input['students'] as $i => $s) {
            $error = 'student:'.($i + 1);
            $name = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $s['full_name']);
            $name = preg_replace(['/[‘’ʼ`´]/u', '/[‐‑–—−]/u', '/\s+/u'], ["'", '-', ' '], $name);
            $name = mb_strtolower(trim($name));
            $s['public_alias'] = trim($s['public_alias'] ?? 'Зірка '.($i + 1));
            $alias = mb_strtolower($s['public_alias']);
            abort_if($name === '' || isset($names[$name]) || isset($aliases[$alias]) || trim($s['activation_code']) !== $s['activation_code'] || $s['activation_code'] === '/start', 422, $error);
            $aliases[$alias] = true;
            $names[$name] = true;
            $enabled = false;
            $subjects = [];
            foreach ($s['courses'] as $code => $group) {
                abort_unless($courses->has($code) && is_string($group) && mb_strlen($group) <= 64, 422, $error);
                $enabled = $enabled || $courses[$code]['is_enabled'];
                $subjects[HumanSnapshot::subject($courses[$code]['subject_key'])] = true;
            }
            abort_unless($enabled, 422, $error);
            foreach ($s['pending_courses'] ?? [] as $code => $group) {
                abort_unless($courses->has($code) && $courses[$code]['is_enabled']
                    && is_string($group) && mb_strlen($group) <= 64, 422, $error);
                $subject = HumanSnapshot::subject($courses[$code]['subject_key']);
                abort_if(isset($subjects[$subject]), 422, $error);
                $subjects[$subject] = true;
            }
            $s['digest'] = bin2hex(self::digest($s['activation_code']));
            unset($s['activation_code']);
            $rows[] = $s;
        }

        if ($request->hasFile('file')) {
            $class = \App\Services\Stars\ClassAccess::teacher($request);
            $proof = bin2hex(self::digest(Actions::hash([$class->class_id, $courses->all(), $rows])));
            if ($request->boolean('preview')) {
                abort_if($class->rows('students')->exists(), 409);

                return ['proof' => $proof, 'students' => array_map(fn ($s) => [
                    $s['full_name'], $s['display_name'], $s['public_alias'], count($s['courses']),
                    ...array_map(fn ($code) => 'Очікує оцінки · '.$courses[$code]['title'], array_keys($s['pending_courses'] ?? [])),
                ], $rows)];
            }
            abort_unless(is_string($request->input('proof')) && hash_equals($proof, $request->input('proof')), 409);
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
            foreach ($rows as $row) {
                $id = $class->rows('students')->insertGetId($base + [
                    'full_name' => $row['full_name'], 'display_name' => $row['display_name'], 'public_alias' => $row['public_alias'],
                ]);
                $student = $base + ['student_id' => $id];
                $class->rows('memberships')->insert($student + ['joined_at' => now('UTC')]);
                $class->rows('activation_codes')->insert($student + ['code_digest' => hex2bin($row['digest'])]);
                $roster = [];
                foreach ($row['courses'] + ($row['pending_courses'] ?? []) as $code => $subgroup) {
                    $roster[] = $student + ['term_id' => $term->id, 'course_id' => $ids[$code], 'subgroup' => $subgroup,
                        'is_expected' => (int) isset($row['courses'][$code])];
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
