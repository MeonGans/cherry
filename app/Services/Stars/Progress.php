<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;

// Each family has its own immutable source. The preview uses exactly the same rules as live updates.
final class Progress
{
    private array $values = [];

    private function __construct(private SchoolClass $class, private int $student)
    {
    }

    public static function preview(SchoolClass $class, int $student, ?string $family = null): array
    {
        $progress = new self($class, $student);
        foreach (['grades', 'earned', 'style', 'games'] as $method) {
            if (! $family || $family === $method) {
                $progress->$method();
            }
        }

        return $progress->values;
    }

    public static function refresh(SchoolClass $class, int $student, string $family): void
    {
        $rows = self::preview($class, $student, $family);
        if ($rows) {
            $class->rows('achievement_progress')->upsert(array_values($rows), ['class_id', 'student_id', 'badge_no', 'scope_key'],
                ['current_value', 'peak_value', 'first_met_at', 'first_action_id', 'last_action_id', 'rule_version', 'updated_at']);
        }
    }

    private function observe(int $badge, int $value, int $threshold, int $action, string $at, int $peak = 0): void
    {
        $old = $this->values[$badge] ?? [];
        $peak = max($peak, $value, $old['peak_value'] ?? 0);
        $this->values[$badge] = $this->class->fields() + ['student_id' => $this->student, 'badge_no' => $badge, 'scope_key' => 'all',
            'rule_version' => config('stars.progress.version'), 'current_value' => $value, 'peak_value' => $peak,
            'first_met_at' => $old['first_met_at'] ?? ($peak >= $threshold ? $at : null),
            'first_action_id' => $old['first_action_id'] ?? ($peak >= $threshold ? $action : null), 'last_action_id' => $action];
    }

    private function source(string $table)
    {
        return $this->class->rows($table)->where('student_id', $this->student);
    }

    private function earned(): void
    {
        foreach ($this->source('transactions')->where('earned_delta', '<>', 0)->orderBy('id')->get(['action_id', 'earned_after', 'posted_at']) as $entry) {
            foreach (config('stars.progress.earned') as $badge => $amount) {
                $this->observe($badge, $entry->earned_after, $amount, $entry->action_id, $entry->posted_at);
            }
        }
    }

    private function grades(): void
    {
        $terms = [];
        $subjects = array_map(HumanSnapshot::subject(...), config('stars.progress.subjects'));
        foreach ($this->source('human_revisions')->where('status', 'confirmed')->orderBy('decision_action_id')->orderBy('id')->get() as $row) {
            $snapshot = json_decode($row->breakdown_json, true, flags: JSON_THROW_ON_ERROR);
            $terms[$snapshot['year_start'] * 10 + $snapshot['term_no']] = $snapshot;
            ksort($terms);
            $high = $perfect = $progress = 0;
            $current = $peak = [];
            foreach ($terms as $term) {
                $progress += $term['progress'];
                foreach ($term['subjects'] as $subject) {
                    $key = HumanSnapshot::subject($subject['subject_key']);
                    foreach ($subject['marks'] as $mark) {
                        if (! is_int($mark)) {
                            continue;
                        }
                        $high += (int) ($mark >= 10);
                        $perfect += (int) ($mark === 12);
                        $current[$key] = $mark >= 10 ? ($current[$key] ?? 0) + 1 : 0;
                        $peak[$key] = max($peak[$key] ?? 0, $current[$key]);
                    }
                }
            }
            $action = $row->decision_action_id;
            $at = $row->confirmed_at;
            $this->observe(1, $progress, 1, $action, $at);
            foreach ($subjects as $badge => $key) {
                $this->observe($badge, $current[$key] ?? 0, 3, $action, $at, $peak[$key] ?? 0);
            }
            $this->observe(10, $perfect, 1, $action, $at);
            $this->observe(11, $high, 10, $action, $at);
        }
    }

    private function style(): void
    {
        $count = 0;
        foreach ($this->source('profile_changes')->orderBy('id')->get() as $row) {
            if ($row->reason === 'initial') {
                $initial = Profile::slots($row);
            } elseif ($row->reason === 'student') {
                $this->observe(17, ++$count, 1, $row->action_id, $row->saved_at);
                $this->observe(18, count(array_diff_assoc(Profile::slots($row), $initial)), 3, $row->action_id, $row->saved_at);
            }
        }
    }

    private function games(): void
    {
        $best = null;
        $count = $improved = 0;
        foreach ($this->source('firefly_games')->where('status', 'completed')->orderBy('end_action_id')->get(['best_length', 'end_action_id', 'ended_at']) as $game) {
            $improved += (int) ($best !== null && $game->best_length > $best);
            $best = max($best ?? 0, $game->best_length);
            $this->observe(20, ++$count, 1, $game->end_action_id, $game->ended_at);
            $this->observe(22, $improved, 1, $game->end_action_id, $game->ended_at);
            $this->observe(23, $improved, 3, $game->end_action_id, $game->ended_at);
        }
    }
}
