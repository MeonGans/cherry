<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Http\Request;

final class HumanSyncService
{
    public function __construct(private LedgerService $ledger)
    {
    }

    public function sync(Request $request): array
    {
        $data = HumanSnapshot::validate(HumanSnapshot::read($request));

        return Actions::run($request, 'human.sync', $data, function (SchoolClass $class, int $action, string $digest) use ($data) {
            $term = $class->term();
            abort_unless($class->class_id === $data['class_id'] && $term->year_start === $data['year_start']
                && $term->term_no === $data['term_no'], 404);
            abort_unless($class->roster_version === $data['roster_version'] && $term->config_version === $data['config_version']
                && $term->sync_version === $data['base_version'], 409);
            $period = $term->published_at ? SemesterService::current($class, true) : null;
            $students = $class->activeStudents()->orderBy('id')->lockForUpdate()->get();
            [$roster, $pending, $disabled] = HumanSnapshot::assignments($class, $term->id);
            $additions = HumanSnapshot::additions($data['students'], $roster, $pending, $disabled);
            foreach ($additions as $studentId => $extra) {
                $roster[$studentId] = ($roster[$studentId] ?? []) + $extra;
            }
            $problem = HumanSnapshot::check($data['students'], $roster, $students->pluck('id')->all());
            $base = $class->fields() + ['term_id' => $term->id];
            $runs = $class->rows('human_runs')->where('term_id', $term->id);
            $run = $class->rows('human_runs')->insertGetId($base + [
                'run_uuid' => $data['run_uuid'], 'payload_hash' => $digest, 'roster_version' => $class->roster_version,
                'config_version' => $term->config_version, 'base_version' => $term->sync_version,
                'status' => 'review', 'action_id' => $action, 'received_at' => StarsClock::now(),
            ]);
            $summary = [
                'run_uuid' => $data['run_uuid'], 'status' => $period ? 'applied' : 'preview', 'credited_count' => 0,
                'unchanged_count' => 0, 'review_count' => 0, 'numeric' => 0, 'total' => 0,
                'review_url' => route('stars.learning', ['run' => $run]), 'sync_version' => $term->sync_version,
            ];
            if ($problem) {
                if (! $period && (clone $runs)->where('status', 'preview')->update(['status' => 'superseded', 'updated_at' => StarsClock::now()])) {
                    $class->rows('human_revisions')->where('term_id', $term->id)->where('status', 'preview')
                        ->update(['status' => 'superseded', 'updated_at' => StarsClock::now()]);
                    $summary['sync_version'] = $this->advance($class, $term);
                }
                $summary['status'] = 'review';
                $summary['reason'] = $problem;
                $summary['review_count'] = $students->count();
            } else {
                if (! $period) {
                    (clone $runs)->where('status', 'preview')->update(['status' => 'superseded', 'updated_at' => StarsClock::now()]);
                }
                // Class lock, roster writes, new revisions and credits share the same transaction.
                // sync_version protects the expanded snapshot without invalidating unrelated pending decisions.
                if ($additions) {
                    $summary['added_courses'] = $this->attach($class, $term->id, $additions, $pending);
                }
                $changed = (bool) $additions;
                foreach ($students as $student) {
                    $changed = $this->revise($class, $term, $period, $student, $run, $action,
                        $data['students'][$student->id], $roster[$student->id], $summary) || $changed;
                }
                if ($changed) {
                    $summary['sync_version'] = $this->advance($class, $term);
                }
                if ($summary['review_count']) {
                    $summary['status'] = 'review';
                }
            }
            $runs->where('id', $run)->update(['status' => $summary['status'], 'summary_json' => json_encode($summary, JSON_THROW_ON_ERROR)]);

            return $summary;
        });
    }

    private function attach(SchoolClass $class, int $term, array $additions, array $pending): array
    {
        $base = $class->fields() + ['term_id' => $term];
        $links = $changes = [];
        foreach ($additions as $student => $courses) {
            foreach ($courses as $code => $course) {
                if (isset($pending[$student][$code])) {
                    $updated = $class->rows('human_roster')->where('term_id', $term)->where('student_id', $student)
                        ->where('course_id', $course['course_id'])->where('subgroup', $course['subgroup'])
                        ->where('is_expected', 0)->update(['is_expected' => 1, 'updated_at' => StarsClock::now()]);
                    abort_unless($updated === 1, 409);
                } else {
                    $links[] = $base + [
                        'student_id' => $student, 'course_id' => $course['course_id'], 'subgroup' => $course['subgroup'],
                    ];
                }
                $changes[] = ['student_id' => $student, 'course_code' => $course['course_code'],
                    'title' => $course['title'], 'subgroup' => $course['subgroup']];
            }
        }
        foreach (array_chunk($links, 100) as $chunk) {
            $class->rows('human_roster')->insert($chunk);
        }

        return $changes;
    }

    private function revise(SchoolClass $class, object $term, ?object $period, object $student, int $run, int $action,
        array $courses, array $roster, array &$summary): bool
    {
        $revisions = $class->rows('human_revisions')->where('term_id', $term->id)->where('student_id', $student->id);
        $last = (clone $revisions)->where('status', 'confirmed')->latest('id')->first();
        $candidate = (clone $revisions)->whereIn('status', ['pending', 'deferred', 'preview'])->latest('id')->first();
        $old = $last ? json_decode($last->breakdown_json, true) : [];
        $detail = HumanSnapshot::calculate($courses, $roster, $old) + [
            'year_start' => $term->year_start, 'term_no' => $term->term_no, 'config_version' => $term->config_version,
        ];
        $summary['total'] += $detail['total'];
        $summary['numeric'] += $detail['numeric'];
        $hash = Actions::hash([$term->config_version, $courses]);
        if ($period && $candidate && hash_equals($candidate->content_hash, $hash)) {
            $summary['review_count']++;

            return false;
        }
        if ($candidate) {
            (clone $revisions)->where('id', $candidate->id)->update(['status' => 'superseded', 'updated_at' => StarsClock::now()]);
        }
        if ($last && hash_equals($last->content_hash, $hash)) {
            $summary['unchanged_count']++;

            return (bool) $candidate;
        }
        $diff = $detail['total'] - ($old['total'] ?? 0);
        $review = $period && ($diff < 0 || $detail['removed'] || ($last && $old['config_version'] !== $term->config_version));
        $base = $class->fields() + ['term_id' => $term->id];
        $id = $class->rows('human_revisions')->insertGetId($base + [
            'student_id' => $student->id, 'run_id' => $run, 'previous_id' => $last?->id, 'content_hash' => $hash,
            'status' => $period ? 'pending' : 'preview', 'diff' => $diff, 'base_points' => $detail['base'],
            'progress_points' => $detail['progress'], 'streak_points' => $detail['streak'],
            'breakdown_json' => json_encode($detail, JSON_THROW_ON_ERROR),
        ]);
        $grades = [];
        foreach ($detail['subjects'] as $subject) {
            foreach ($subject['marks'] as $offset => $mark) {
                $grades[] = [
                    'class_id' => $class->class_id, 'term_id' => $term->id, 'revision_id' => $id, 'created_at' => $base['created_at'],
                    'course_id' => $subject['course_id'], 'subgroup' => $subject['subgroup'], 'ordinal' => $offset + 1,
                    'mark_kind' => is_int($mark) ? 'number' : ($mark === null ? 'empty' : 'na'), 'mark' => is_int($mark) ? $mark : null,
                ];
            }
        }
        foreach (array_chunk($grades, 100) as $part) {
            $class->rows('human_grades')->insert($part);
        }
        if ($review) {
            $summary['review_count']++;
        } elseif ($period) {
            $this->confirm($class, $period, $student, $action, $revisions->find($id));
            $summary[$diff ? 'credited_count' : 'unchanged_count']++;
        }

        return true;
    }

    private function confirm(SchoolClass $class, object $period, object $student, int $action, object $revision): void
    {
        $detail = json_decode($revision->breakdown_json, true, flags: JSON_THROW_ON_ERROR) + ['revision_id' => $revision->id];
        $origin = $class->rows('human_revisions')->where('student_id', $student->id)->where('term_id', $revision->term_id)
            ->where('status', 'confirmed')->whereNotNull('transaction_id')->latest('id')->value('transaction_id');
        $kind = $detail['correction'] || $revision->diff < 0 ? 'human_adjust' : 'human';
        $tx = $this->ledger->post($class, $action, $period, $student, $kind, $revision->diff, $detail, null, $origin);
        $class->rows('human_revisions')->where('id', $revision->id)->update([
            'status' => 'confirmed', 'confirmed_at' => StarsClock::now(), 'decision_action_id' => $action,
            'transaction_id' => $tx, 'updated_at' => StarsClock::now(),
        ]);
        Progress::refresh($class, $student->id, 'grades');
    }

    public function publish(Request $request, int $run): array
    {
        return Actions::run($request, 'human.publish', [$run], function ($class, $action) use ($run) {
            $term = $class->term();
            $snapshot = $class->rows('human_runs')->where('term_id', $term->id)->find($run);
            abort_unless($snapshot, 404);
            abort_if($term->published_at || $snapshot->status !== 'preview' || $snapshot->base_version + 1 !== $term->sync_version
                || $snapshot->roster_version !== $class->roster_version || $snapshot->config_version !== $term->config_version, 409);
            $period = SemesterService::current($class, true);
            $students = $class->activeStudents()->orderBy('id')->lockForUpdate()->get();
            $rows = $class->rows('human_revisions')->where('run_id', $run)->where('status', 'preview')->get()->keyBy('student_id');
            abort_if($rows->count() !== config('stars.expected_students') || $rows->count() !== $students->count(), 409);
            if (! $class->rows('human_terms')->whereNotNull('published_at')->exists()) {
                abort_if($class->rows('transactions')->exists()
                    || $students->contains(fn ($student) => $student->balance !== 0 || $student->total_earned_stars !== 0), 409);
            }
            foreach ($students as $student) {
                abort_unless($rows->has($student->id), 409);
                $this->confirm($class, $period, $student, $action, $rows[$student->id]);
            }
            $class->rows('human_runs')->where('id', $run)->update(['status' => 'applied', 'updated_at' => StarsClock::now()]);
            $version = $this->advance($class, $term, ['published_at' => StarsClock::now(), 'published_action_id' => $action]);

            return ['run' => $run, 'total' => $rows->sum('diff'), 'sync_version' => $version];
        });
    }

    public function decide(Request $request, int $revision): array
    {
        $decision = $request->input('decision');
        abort_unless(in_array($decision, ['defer', 'confirm'], true), 422);

        return Actions::run($request, 'human.decision', [$revision, $decision], function ($class, $action) use ($revision, $decision) {
            $term = $class->term();
            $row = $class->rows('human_revisions')->where('term_id', $term->id)->find($revision);
            abort_unless($row, 404);
            $run = $class->rows('human_runs')->find($row->run_id);
            abort_unless(in_array($row->status, ['pending', 'deferred'], true) && $run->config_version === $term->config_version
                && $run->roster_version === $class->roster_version, 409);
            if ($decision === 'defer') {
                abort_unless($row->status === 'pending', 409);
                $class->rows('human_revisions')->where('id', $revision)->update(['status' => 'deferred',
                    'decision_action_id' => $action, 'updated_at' => StarsClock::now()]);
            } else {
                $period = SemesterService::current($class, true);
                $student = $class->activeStudents()->lockForUpdate()->find($row->student_id);
                abort_unless($student, 404);
                $this->confirm($class, $period, $student, $action, $row);
            }

            return compact('revision', 'decision') + ['sync_version' => $this->advance($class, $term)];
        });
    }

    public function changePending(Request $request, int $student, int $course): array
    {
        $data = $request->validate([
            'term_id' => 'required|integer', 'sync_version' => 'required|integer',
            'choice' => 'required|string|max:96', 'confirmed' => 'accepted',
        ]);

        return Actions::run($request, 'human.pending', [$student, $course, $data], function ($class) use ($student, $course, $data) {
            $term = $class->term();
            abort_unless($term->id === (int) $data['term_id'] && $term->sync_version === (int) $data['sync_version'], 409);
            abort_unless($class->activeStudents()->where('id', $student)->exists(), 404);
            [, $waiting] = HumanSnapshot::assignments($class, $term->id);
            $old = collect($waiting[$student] ?? [])->firstWhere('course_id', $course) ?? abort(409);
            $target = $old['choices'][$data['choice']] ?? abort(422);
            $updated = $class->rows('human_roster')->where('term_id', $term->id)->where('student_id', $student)
                ->where('course_id', $course)->where('is_expected', 0)->update([
                    'course_id' => $target['course_id'], 'subgroup' => $target['subgroup'], 'updated_at' => StarsClock::now(),
                ]);
            abort_unless($updated === 1, 409);
            if (! $term->published_at) {
                foreach (['human_runs', 'human_revisions'] as $table) {
                    $class->rows($table)->where('term_id', $term->id)->where('status', 'preview')
                        ->update(['status' => 'superseded', 'updated_at' => StarsClock::now()]);
                }
            }

            return ['student' => $student, 'before' => $course, 'after' => $target['course_id'],
                'subgroup' => $target['subgroup'], 'sync_version' => $this->advance($class, $term)];
        });
    }

    public function toggle(Request $request, int $course): array
    {
        $request->validate(['is_enabled' => 'required|boolean', 'config_version' => 'required|integer']);
        $enabled = $request->boolean('is_enabled');
        $version = $request->integer('config_version');

        return Actions::run($request, 'human.course', [$course, $enabled, $version], function ($class) use ($course, $enabled, $version) {
            $term = $class->term();
            $row = $class->rows('human_courses')->where('term_id', $term->id)->find($course);
            abort_unless($row, 404);
            abort_unless($term->config_version === $version && (bool) $row->is_enabled !== $enabled, 409);
            $class->rows('human_courses')->where('id', $course)->update(['is_enabled' => $enabled, 'updated_at' => StarsClock::now()]);
            $this->advance($class, $term, ['config_version' => $version + 1]);
            foreach (['human_runs', 'human_revisions'] as $table) {
                $class->rows($table)->where('term_id', $term->id)->whereIn('status', ['preview', 'pending', 'deferred'])
                    ->update(['status' => 'superseded', 'updated_at' => StarsClock::now()]);
            }

            return ['course' => $course, 'before' => $row->is_enabled, 'after' => $enabled];
        });
    }

    private function advance(SchoolClass $class, object $term, array $values = []): int
    {
        $class->rows('human_terms')->where('id', $term->id)->increment('sync_version', 1, $values + ['updated_at' => StarsClock::now()]);

        return $term->sync_version + 1;
    }
}
