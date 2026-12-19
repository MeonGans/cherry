<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

final class HumanSnapshot
{
    public static function read(Request $request): array
    {
        $file = $request->file('file');
        abort_unless($file ? $file instanceof UploadedFile && $file->isValid() && $file->getSize() <= 2097152 : $request->isJson(), 422);
        $raw = $file ? $file->get() : $request->getContent();
        abort_if(strlen($raw) > 2097152, 422);
        // Laravel's global normalization would turn an empty subgroup into null.
        // An empty JSON object must never be accepted as an empty list of grades.
        $document = json_decode($raw, false, 16);
        abort_unless(is_object($document) && is_array($document->students ?? null), 422);
        if (property_exists($document, 'schema')) {
            foreach ($document->students as $row) {
                abort_unless(is_array($row->courses ?? null), 422);
                foreach ($row->courses as $course) {
                    abort_unless(is_array($course->marks ?? null), 422);
                }
            }
        }
        unset($document);
        $input = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);

        return $input;
    }

    private static function exact(mixed $row, array $keys): void
    {
        abort_unless(is_array($row) && count($row) === count($keys) && ! array_diff($keys, array_keys($row)), 422);
    }

    public static function validate(array $data): array
    {
        $numbers = ['class_id', 'year_start', 'term_no', 'roster_version', 'config_version', 'base_version'];
        self::exact($data, [...$numbers, 'schema', 'run_uuid', 'students']);
        foreach ($numbers as $field) {
            abort_unless(is_int($data[$field]) && $data[$field] >= 0, 422);
        }
        abort_unless($data['schema'] === 1 && Str::isUuid($data['run_uuid']) && is_array($data['students'])
            && array_is_list($data['students']) && count($data['students']) <= 100, 422);
        $data['run_uuid'] = strtolower($data['run_uuid']);
        $rows = [];
        foreach ($data['students'] as $row) {
            self::exact($row, ['student_id', 'courses']);
            $id = $row['student_id'];
            abort_unless(is_int($id) && $id > 0 && ! isset($rows[$id]) && is_array($row['courses'])
                && array_is_list($row['courses']) && count($row['courses']) <= 80, 422);
            $courses = [];
            foreach ($row['courses'] as $course) {
                self::exact($course, ['course_code', 'subgroup', 'marks']);
                $code = $course['course_code'];
                $marks = $course['marks'];
                abort_unless(is_string($code) && ! isset($courses[$code]) && is_string($course['subgroup'])
                    && is_array($marks) && array_is_list($marks) && count($marks) <= 500, 422);
                foreach ($marks as $mark) {
                    abort_unless($mark === null || $mark === 'NA' || (is_int($mark) && $mark >= 1 && $mark <= 12), 422);
                }
                $courses[$code] = $course;
            }
            ksort($courses, SORT_STRING);
            $rows[$id] = $courses;
        }
        ksort($rows, SORT_NUMERIC);
        $data['students'] = $rows;

        return $data;
    }

    public static function roster(SchoolClass $class, int $term): array
    {
        $courses = $class->rows('human_courses')->where('term_id', $term)->where('is_enabled', 1)->get()->keyBy('id');
        $map = [];
        foreach ($class->rows('human_roster')->where('term_id', $term)->where('is_expected', 1)->get() as $row) {
            if ($course = $courses->get($row->course_id)) {
                $map[$row->student_id][$course->course_code] = [
                    'course_code' => $course->course_code, 'subgroup' => $row->subgroup, 'course_id' => $course->id,
                    'title' => $course->title, 'subject_key' => $course->subject_key,
                ];
            }
        }

        return $map;
    }

    public static function context(SchoolClass $class): array
    {
        $term = $class->term();
        $map = self::roster($class, $term->id);
        $students = [];
        foreach ($class->activeStudents()->orderBy('id')->get() as $student) {
            $students[] = ['student_id' => $student->id, 'full_name' => $student->full_name,
                'courses' => array_values(array_map(fn ($c) => array_intersect_key($c, array_flip(['course_code', 'subgroup'])), $map[$student->id] ?? []))];
        }

        return ['schema' => 1, 'class_id' => $class->class_id, 'year_start' => $term->year_start, 'term_no' => $term->term_no,
            'roster_version' => $class->roster_version, 'config_version' => $term->config_version,
            'sync_version' => $term->sync_version, 'students' => $students,
            'disabled_courses' => $class->rows('human_courses')->where('term_id', $term->id)->where('is_enabled', 0)->pluck('course_code')];
    }

    public static function check(array $rows, array $roster, array $ids): ?string
    {
        $missing = ! $ids || array_keys($rows) !== $ids;
        foreach ($rows as $id => $courses) {
            abort_unless(in_array($id, $ids, true), 404);
            foreach ($courses as $code => $course) {
                $expected = $roster[$id][$code] ?? null;
                abort_unless($expected && $expected['course_code'] === $course['course_code']
                    && $expected['subgroup'] === $course['subgroup'], 422);
            }
            if (! $courses || count($courses) !== count($roster[$id] ?? [])) {
                $missing = true;
            }
        }

        return $missing ? 'Неповний список учнів або курсів. Повторіть зчитування.' : null;
    }

    public static function calculate(array $courses, array $expected, array $old): array
    {
        $numeric = $base = $progress = $streak = 0;
        $removed = $corrected = false;
        $subjects = [];
        $previous = array_column($old['subjects'] ?? [], null, 'course_code');
        foreach ($courses as $code => $course) {
            $control = null;
            $points = $bonus = $series = 0;
            $marks = $course['marks'];
            $before = $previous[$code] ?? [];
            unset($previous[$code]);
            $oldMarks = $before['marks'] ?? [];
            $lost = count($marks) < count($oldMarks)
                || count(array_filter($marks, 'is_int')) < count(array_filter($oldMarks, 'is_int'));
            $changed = array_slice($marks, 0, count($oldMarks)) !== $oldMarks;
            $removed = $removed || $lost;
            $corrected = $corrected || $changed;
            foreach ($marks as $mark) {
                if (! is_int($mark)) {
                    continue;
                }
                $numeric++;
                $points += [0, 1, 1, 1, 2, 2, 2, 3, 3, 4, 6, 7, 10][$mark];
                $control ??= $mark;
                if ($mark - $control >= 2) {
                    $bonus += $mark - $control >= 4 ? 4 : 2;
                    $control = $mark;
                }
                $series = $mark >= 10 ? $series + 1 : 0;
                if ($series >= 3) {
                    $streak = 5;
                }
            }
            $base += $points;
            $progress += $bonus;
            $subjects[] = $expected[$code] + [
                'marks' => $marks, 'previous_marks' => $oldMarks, 'correction' => $changed,
                'base' => $points, 'progress' => $bonus, 'base_diff' => $points - ($before['base'] ?? 0),
                'progress_diff' => $bonus - ($before['progress'] ?? 0),
            ];
        }
        // A disabled subject contributes only its prior confirmed amount, never new grades.
        $excluded = [];
        foreach ($previous as $before) {
            $excluded[] = ['title' => $before['title'], 'delta' => -$before['base'] - $before['progress']];
        }

        return compact('numeric', 'base', 'progress', 'streak', 'subjects', 'excluded') + [
            'version' => 1, 'removed' => $removed || (bool) $excluded, 'correction' => $corrected || (bool) $excluded,
            'streak_diff' => $streak - ($old['streak'] ?? 0), 'total' => $base + $progress + $streak,
        ];
    }
}
