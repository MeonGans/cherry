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

    public static function assignments(SchoolClass $class, int $term): array
    {
        $courses = $class->rows('human_courses')->where('term_id', $term)->get()->keyBy('id');
        $map = $pending = $disabled = [];
        foreach ($class->rows('human_roster')->where('term_id', $term)->get() as $row) {
            if ($course = $courses->get($row->course_id)) {
                $entry = [
                    'course_code' => $course->course_code, 'subgroup' => $row->subgroup, 'course_id' => $course->id,
                    'title' => $course->title, 'subject_key' => $course->subject_key,
                ];
                if (! $course->is_enabled) {
                    $disabled[$row->student_id][self::subject($course->subject_key)] = true;
                } elseif ($row->is_expected) {
                    $map[$row->student_id][$course->course_code] = $entry;
                } else {
                    $pending[$row->student_id][$course->course_code] = $entry;
                }
            }
        }

        // An unconfirmed assignment can only be corrected to an existing group of this subject.
        $groups = [];
        foreach ($map as $assigned) {
            foreach ($assigned as $item) {
                $groups[self::subject($item['subject_key'])][$item['course_id'].'-'.$item['subgroup']] = $item;
            }
        }
        foreach ($pending as $student => $list) {
            foreach ($list as $code => $item) {
                $choices = $groups[self::subject($item['subject_key'])] ?? [];
                unset($choices[$item['course_id'].'-'.$item['subgroup']]);
                $pending[$student][$code]['choices'] = $choices;
            }
        }

        return [$map, $pending, $disabled];
    }

    public static function context(SchoolClass $class): array
    {
        $term = $class->term();
        [$map, $pending] = self::assignments($class, $term->id);
        $pairs = fn ($list) => array_values(array_map(fn ($c) => array_intersect_key($c, array_flip(['course_code', 'subgroup'])), $list));
        $students = [];
        foreach ($class->activeStudents()->orderBy('id')->get() as $student) {
            $students[] = ['student_id' => $student->id, 'full_name' => $student->full_name,
                'courses' => $pairs($map[$student->id] ?? []),
                'pending_courses' => array_values(array_map(fn ($c) => [
                    'course_code' => $c['course_code'], 'subgroup' => $c['subgroup'],
                    'other_codes' => array_values(array_diff(array_column($c['choices'], 'course_code'), [$c['course_code']])),
                ], $pending[$student->id] ?? []))];
        }

        return ['schema' => 1, 'class_id' => $class->class_id, 'year_start' => $term->year_start, 'term_no' => $term->term_no,
            'roster_version' => $class->roster_version, 'config_version' => $term->config_version,
            'sync_version' => $term->sync_version, 'students' => $students,
            'disabled_courses' => $class->rows('human_courses')->where('term_id', $term->id)->where('is_enabled', 0)->pluck('course_code')];
    }

    // The importer uses unique keys for separate HUMAN groups of the same subject.
    public static function subject(string $key): string
    {
        return preg_replace('/_group[0-9]+$/iD', '', mb_strtolower($key));
    }

    // Propose additions in memory. Never learn a code/subgroup from the incoming packet itself.
    public static function additions(array $rows, array $roster, array $pending, array $disabled): array
    {
        $known = [];
        foreach ($roster as $courses) {
            foreach ($courses as $course) {
                $known[$course['course_code']][$course['subgroup']] = $course;
            }
        }

        $added = [];
        foreach ($rows as $student => $courses) {
            $existing = $roster[$student] ?? [];
            $extra = array_diff_key($courses, $existing);
            if (! $extra) {
                continue;
            }
            $subjects = $disabled[$student] ?? [];
            foreach ($existing as $course) {
                $subjects[self::subject($course['subject_key'])] = true;
            }
            foreach ($pending[$student] ?? [] as $course) {
                $subjects[self::subject($course['subject_key'])] = $course['course_code'];
            }
            foreach ($extra as $code => $incoming) {
                $course = $pending[$student][$code] ?? $known[$code][$incoming['subgroup']] ?? abort(422);
                abort_unless($course['subgroup'] === $incoming['subgroup'], 422);
                $subject = self::subject($course['subject_key']);
                abort_if(isset($subjects[$subject]) && $subjects[$subject] !== $incoming['course_code'], 422);
                abort_if(! array_filter($incoming['marks'], fn ($mark) => $mark !== null), 422);
                $subjects[$subject] = true;
                unset($course['choices']);
                $added[$student][$code] = $course;
            }
        }

        return $added;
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
