<?php

namespace App\Services\Stars\Lab;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Actions;
use App\Services\Stars\Catalog;
use App\Services\Stars\GameWeek;
use App\Services\Stars\Profile;
use App\Services\Stars\Progress;
use App\Services\Stars\Scheduling\Outbox;
use App\Services\Stars\SemesterService;
use App\Services\Stars\Shop;
use App\Services\Stars\StarsClock;
use App\Services\Stars\TicketService;

final class Scenarios
{
    public function __construct(private Mirror $mirror, private TicketService $tickets, private Shop $shop) {}

    public function apply(SchoolClass $class, int $action, array $data): array
    {
        abort_unless(config('stars.lab'), 404);
        $student = $class->activeStudents()->orderBy('id')->lockForUpdate()->first() ?? abort(409);
        $op = $data['scenario'];
        $now = StarsClock::now();
        $period = SemesterService::current($class, true);
        switch ($op) {
            case 'balance':
                $delta = (int) $data['balance'] - $student->balance;
                if ($delta) {
                    $this->mirror->credit($class, $student, $action, 'manual', $delta, []);
                }
                break;
            case 'plus':
                $this->mirror->credit($class, $student, $action, 'manual', 10, []);
                break;
            case 'grade':
                $this->mirror->credit($class, $student, $action, 'human', 15,
                    ['base' => 8, 'progress' => 2, 'progress_diff' => 2, 'streak' => 5, 'streak_diff' => 5]);
                break;
            case 'adjust':
                $this->mirror->credit($class, $student, $action, 'human_adjust', -5, ['base' => 5, 'total' => 5]);
                break;
            case 'award':
                $class->rows('notices')->insert($class->fields() + ['action_id' => $action, 'student_id' => $student->id,
                    'kind' => 'award', 'visible_at' => $now, 'notice_key' => hash('sha256', "lab/$action", true),
                    'data_json' => json_encode(['label' => 'TEST · Перша перемога'], JSON_THROW_ON_ERROR)]);
                break;
            case 'collector':
                Profile::initialize($class, $student->id);
                $items = collect(Shop::catalog($class, $student)['items'])->filter(fn ($i) => $i['selling'] && ! $i['owned']);
                abort_if($items->isEmpty(), 409);
                $this->mirror->credit($class, $student, $action, 'manual', $items->sum('paid_price') + max(0, -$student->balance), []);
                foreach ($items as $item) {
                    $purchase = Actions::system($class, 'lab.shop', $action.'/'.$item['item_id']);
                    $result = $this->shop->purchase($class, $purchase, $student, [
                        'balance' => $student->balance, 'items' => [$item], 'total' => $item['paid_price']]);
                    $student->balance = $result['balance'];
                }
                break;
            case 'exchange':
                $this->open($class, $period);
                break;
            case 'tickets':
            case 'crowd':
                abort_unless($period->open, 409);
                $window = $period->window;
                $count = $op === 'crowd' ? 1 : 3;
                $owners = $op === 'crowd' ? $class->activeStudents()->lockForUpdate()->get() : [$student];
                foreach ($owners as $owner) {
                    $limit = $class->rows('transactions')->where('limit_semester_id', $period->id)->where('student_id', $owner->id)->sum('limit_delta');
                    $need = $window->ticket_price * $count - min($owner->balance, $limit);
                    if ($need > 0) {
                        $this->mirror->credit($class, $owner, $action, 'manual', $need, []);
                    }
                    $result = $this->tickets->purchase($class, $action, $owner, ['quantity' => $count,
                        'ticket_price' => $window->ticket_price, 'version' => $window->version], $window->id);
                    abort_if(isset($result['closed']), 409);
                }
                break;
            case 'remind':
                abort_unless($period->open && $student->telegram_id && $student->notify_tickets
                    && ! Outbox::quiet($now->setTimezone(StarsClock::kyiv()))
                    && SemesterService::balance($class, $student, $period)['available'] >= $period->window->ticket_price, 409);
                $class->rows('exchanges')->where('id', $period->window->id)->update(['remind_at' => $now, 'reminder_done_at' => null]);
                Outbox::scheduled($class, GameWeek::activate($class), SemesterService::current($class));
                Outbox::collect($class);
                break;
            case 'close':
                abort_unless($period->open && $period->window->opens_at < $now->format('Y-m-d H:i:s.u'), 409);
                $class->rows('exchanges')->where('id', $period->window->id)->update(['closes_at' => $now, 'remind_at' => $now->subMinute()]);
                SemesterService::current($class, true);
                break;
            case 'game':
                $this->game($class, $student, $action, $data);
                break;
            default:
                abort(422);
        }

        return ['scenario' => $op];
    }

    private function open(SchoolClass $class, object $period): void
    {
        $now = StarsClock::now();
        $event = $class->rows('wheel_events')->where('semester_id', $period->id)->first();
        abort_if(($event && $event->status !== 'draft') || $class->rows('wheel_events')->where('status', 'live')->exists(), 409);
        $name = 'TEST · Колесо №'.$period->id;
        $id = $event?->id ?? $class->rows('wheel_events')->insertGetId($class->fields() + [
            'name' => $name, 'semester_id' => $period->id, 'status' => 'draft']);
        $class->rows('wheel_events')->where('id', $id)->update(['status' => 'planned', 'name' => $name, 'wheel_starts_at' => null]);
        $class->rows('exchanges')->updateOrInsert(['class_id' => $class->class_id, 'event_id' => $id],
            $class->fields() + ['opens_at' => $now, 'closes_at' => $now->addDay(), 'remind_at' => $now->addHours(21),
                'ticket_price' => 30, 'status' => 'scheduled', 'version' => ($period->window?->version ?? 0) + 1]);
        Catalog::wheel($class, $id, $name, true);
        foreach ([30, 50, 100] as $amount) {
            $class->rows('wheel_prizes')->insertOrIgnore($class->fields() + ['event_id' => $id, 'kind' => 'stars',
                'prize_key' => 'stars/'.$amount, 'label' => $amount.' ⭐', 'stars_amount' => $amount,
                'initial_qty' => 50, 'remaining_qty' => 50]);
        }
    }

    private function game(SchoolClass $class, object $student, int $action, array $data): void
    {
        $week = GameWeek::activate($class);
        $now = StarsClock::now();
        $id = $student->id;
        $combo = $data['mode'] === 'combo';
        $class->rows('game_weeks')->where('id', $week->id)->update(['game_mode' => $combo ? 'active' : $data['mode'],
            'multiplier' => $combo ? 2 : 1, 'announce' => 0, 'activated_at' => $now]);
        $class->rows('firefly_games')->where('student_id', $id)->where('status', 'playing')->update([
            'status' => 'abandoned', 'sequence_json' => null, 'ended_at' => $now, 'updated_at' => $now]);
        $key = ['student_id' => $id, 'week_id' => $week->id];
        if (! empty($data['reset_reward'])) {
            $class->rows('firefly_rewards')->where($key)->delete();
        }
        if (isset($data['record'])) {
            $score = (int) $data['record'];
            $class->rows('firefly_records')->where('student_id', $id)->delete();
            if ($score) {
                $game = $class->rows('firefly_games')->insertGetId($class->fields() + $key + [
                    'start_action_id' => Actions::system($class, 'lab.record', (string) $action), 'level_no' => $score - 1,
                    'best_length' => $score, 'started_at' => $now, 'ended_at' => $now, 'end_action_id' => $action, 'status' => 'completed']);
                $class->rows('firefly_records')->insert($class->fields() + ['student_id' => $id, 'game_id' => $game,
                    'games_completed' => 1, 'improvements' => 0, 'best_length' => $score, 'achieved_at' => $now]);
            }
            Progress::refresh($class, $id, 'games');
        }
        if ($data['mode'] === 'paused') {
            return;
        }
        $level = (int) $data['level'];
        $sequence = ! empty($data['sequence']) ? array_map('intval', str_split($data['sequence']))
            : array_map(fn () => random_int(1, 9), range(1, $level + 2));
        abort_unless(count($sequence) === $level + 2, 422);
        $class->rows('firefly_games')->insert($class->fields() + $key + ['start_action_id' => $action,
            'level_no' => $level, 'sequence_json' => json_encode($sequence), 'best_length' => $level === 1 ? 0 : $level + 1,
            'started_at' => $now, 'status' => 'playing']);
    }
}
