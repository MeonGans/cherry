<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Http\Request;

final class WheelService
{
    public function __construct(private WheelAdapter $adapter, private TicketService $tickets, private LedgerService $ledger)
    {
    }

    public function command(Request $request, int $event, string $command): array
    {
        $data = ['event_id' => $event] + $request->validate(match ($command) {
            'skip', 'spin', 'shown' => ['ticket_id' => 'required|integer|min:1'],
            'finish' => ['preview' => 'required|string|size:64', 'confirmed' => 'accepted'],
            'start' => [],
            default => abort(404),
        });

        return Actions::run($request, 'wheel.'.$command, $data, function ($class, $action) use ($event, $data, $command) {
            $period = SemesterService::current($class, true);
            $row = $class->rows('wheel_events')->lockForUpdate()->find($event) ?? abort(404);
            $window = $class->rows('exchanges')->where('event_id', $event)->lockForUpdate()->first();
            abort_unless($window?->status === 'closed', 409);
            $now = StarsClock::now();
            if ($command === 'start') {
                abort_unless($row->status === 'planned' && (! $row->wheel_starts_at || $row->wheel_starts_at <= $now->format('Y-m-d H:i:s.u')), 409);
                $this->adapter->checkChest($class, $event);
                // A cancellation after closing can leave two tickets of the same student together.
                self::prepareQueue($class, $event);
                $class->rows('wheel_events')->where('id', $event)->update(['status' => 'live', 'updated_at' => $now]);
                $this->advance($class, $event);

                return ['event_id' => $event];
            }
            if ($command === 'finish') {
                if ($row->finish_action_id) {
                    return json_decode($class->rows('actions')->find($row->finish_action_id)->result_json, true);
                }
                abort_unless($row->status === 'live', 409);

                return $this->finish($class, $period, $window, $action, $data['preview']);
            }

            $id = (int) $data['ticket_id'];
            $spin = $class->rows('spins')->where('event_id', $event)->where('ticket_id', $id)->first();
            if ($command === 'shown') {
                abort_unless($spin, 409);
                if (! $spin->shown_at) {
                    $class->rows('spins')->where('id', $spin->id)->update(['shown_at' => $now, 'updated_at' => $now]);
                    if ($row->status === 'live') {
                        $this->advance($class, $event);
                    }
                }

                return ['event_id' => $event, 'spin_id' => $spin->id];
            }
            if ($spin && $command === 'spin') {
                return ['event_id' => $event, 'spin_id' => $spin->id, 'result' => json_decode($spin->result_json, true)];
            }
            abort_unless($row->status === 'live' && ! $class->rows('spins')->where('event_id', $event)->whereNull('shown_at')->exists(), 409);
            $query = $class->rows('tickets')->where('event_id', $event)->where('id', $id)->where('status', 'current');
            $student = $class->activeStudents()->lockForUpdate()->find($query->value('student_id')) ?? abort(409);
            $ticket = $query->lockForUpdate()->first() ?? abort(409);
            if ($command === 'skip') {
                $query->update(['status' => 'skipped', 'updated_at' => $now]);
                $this->advance($class, $event);

                return ['event_id' => $event, 'skipped' => $id];
            }

            [$prize, $item, $result] = $this->adapter->reserve($class, $event, $student->id);
            $tx = null;
            if ($prize->kind === 'stars') {
                $tx = $this->ledger->post($class, $action, $period, $student, 'wheel_stars', $prize->stars_amount,
                    ['version' => 1, 'event_id' => $event, 'ticket_id' => $id], 'Виграш на Колесі');
            }
            $spinId = $class->rows('spins')->insertGetId($class->fields() + [
                'event_id' => $event, 'ticket_id' => $id, 'student_id' => $student->id, 'prize_id' => $prize->id,
                'item_id' => $item?->id, 'transaction_id' => $tx, 'action_id' => $action,
                'result_json' => json_encode($result, JSON_THROW_ON_ERROR), 'decided_at' => $now,
            ]);
            if ($item) {
                $class->rows('inventory')->insert($class->fields() + [
                    'student_id' => $student->id, 'item_id' => $item->id, 'source' => 'wheel',
                    'spin_id' => $spinId, 'action_id' => $action, 'acquired_at' => $now,
                ]);
            }
            abort_unless($query->update(['status' => 'used', 'updated_at' => $now]) === 1, 409);

            return ['event_id' => $event, 'spin_id' => $spinId, 'result' => $result];
        });
    }

    /** Called under the event lock at exchange close and before the first ticket is announced. */
    public static function prepareQueue(SchoolClass $class, int $event): void
    {
        $issued = $class->rows('tickets')->where('event_id', $event)->where('status', 'issued');
        $tickets = (clone $issued)->orderBy('draw_order')->orderBy('id')->lockForUpdate()
            ->get(['id', 'student_id', 'draw_order'])->all();
        if (! $tickets) {
            return;
        }

        $positions = array_column($tickets, 'draw_order');
        if ($positions[0] === null) {
            for ($i = count($tickets) - 1; $i > 0; $i--) {
                $j = random_int(0, $i);
                [$tickets[$i], $tickets[$j]] = [$tickets[$j], $tickets[$i]];
            }
        }
        $order = self::interleave($tickets);
        if ($positions[0] !== null) {
            if ($order === array_column($tickets, 'id')) {
                return;
            }
            // Free the unique positions before swapping them. Voided tickets keep their own slots.
            $issued->update(['draw_order' => null]);
        }
        $now = StarsClock::now();
        foreach ($order as $index => $id) {
            $class->rows('tickets')->where('id', $id)->update(['draw_order' => $positions[$index] ?? $index + 1, 'updated_at' => $now]);
        }
    }

    private static function interleave(array $tickets): array
    {
        $groups = [];
        foreach (array_reverse($tickets, true) as $rank => $ticket) {
            $groups[$ticket->student_id][$rank] = $ticket->id;
        }

        $order = [];
        $last = null;
        for ($left = count($tickets); $left > 0; $left--) {
            $next = null;
            foreach (array_keys($groups) as $student) {
                if ($student === $last && count($groups) > 1) {
                    continue;
                }
                // A majority must go first to leave enough other tickets as separators.
                if (count($groups[$student]) * 2 > $left) {
                    $next = $student;
                    break;
                }
                // Otherwise use the earliest eligible ticket in the shuffled order.
                if ($next === null || array_key_last($groups[$student]) < array_key_last($groups[$next])) {
                    $next = $student;
                }
            }
            $order[] = array_pop($groups[$next]);
            if (! $groups[$next]) {
                unset($groups[$next]);
            }
            $last = $next;
        }

        return $order;
    }

    private function advance(SchoolClass $class, int $event): void
    {
        $queue = $class->rows('tickets')->where('event_id', $event)->whereIn('status', ['next', 'issued'])
            ->orderBy('draw_order')->limit(2)->lockForUpdate()->get();
        foreach ($queue as $index => $ticket) {
            $class->rows('tickets')->where('id', $ticket->id)->update([
                'status' => $index ? 'next' : 'current', 'updated_at' => StarsClock::now(),
            ]);
        }
    }

    public function claim(Request $request, int $spin): array
    {
        return Actions::run($request, 'wheel.claim', compact('spin'), function ($class, $action) use ($spin) {
            $row = $class->rows('spins')->lockForUpdate()->find($spin) ?? abort(404);
            abort_unless($row->shown_at, 409);
            if (! $row->claimed_at) {
                $now = StarsClock::now();
                $class->rows('spins')->where('id', $spin)->update(['claimed_at' => $now, 'claim_action_id' => $action, 'updated_at' => $now]);
                $result = json_decode($row->result_json, true, flags: JSON_THROW_ON_ERROR);
                $this->notice($class, $row->student_id, $action, 'wheel_claim', $spin, [
                    'spin_id' => $spin, 'event_id' => $row->event_id, 'ticket_id' => $row->ticket_id,
                    'label' => $result['label'].(isset($result['unit']) ? ' · '.$result['unit'] : ''),
                ]);
            }

            return ['event_id' => $row->event_id, 'spin_id' => $spin];
        });
    }

    private function notice(SchoolClass $class, int $student, int $action, string $kind, int $id, array $data): void
    {
        $class->rows('notices')->insert($class->fields() + [
            'student_id' => $student, 'action_id' => $action, 'notice_key' => hash('sha256', "$kind/$id/$student", true),
            'kind' => $kind, 'data_json' => json_encode(['version' => 1] + $data, JSON_THROW_ON_ERROR), 'visible_at' => StarsClock::now(),
        ]);
    }

    private function unused(SchoolClass $class, int $event)
    {
        return $class->rows('tickets')->where('event_id', $event)->whereNull('refund_id')
            ->whereIn('status', ['issued', 'current', 'next', 'skipped'])
            ->whereNotIn('id', $class->rows('spins')->where('event_id', $event)->select('ticket_id'))->orderBy('id');
    }

    public function preview(SchoolClass $class, int $event): array
    {
        $tickets = $this->unused($class, $event)->get();
        $pending = $class->rows('spins')->where('event_id', $event)->whereNull('claimed_at')->orderBy('id')->pluck('ticket_id')->all();

        return ['count' => $tickets->count(), 'total' => $tickets->sum('paid_price'), 'pending' => $pending,
            'preview' => bin2hex(Actions::hash([$event, $tickets->pluck('paid_price', 'id')->all(), $pending]))];
    }

    private function finish(SchoolClass $class, object $period, object $window, int $action, string $preview): array
    {
        $event = $window->event_id;
        $summary = $this->preview($class, $event);
        abort_unless(hash_equals($summary['preview'], $preview), 409);
        $owners = $class->activeStudents()->whereIn('id', $this->unused($class, $event)->select('student_id'))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $groups = $this->unused($class, $event)->lockForUpdate()->get()->groupBy('student_id');
        foreach ($groups as $student => $tickets) {
            $owner = $owners->get($student) ?? abort(409);
            foreach ($tickets as $ticket) {
                $this->tickets->refund($class, $action, $period, $window->next_semester_id, $owner, $ticket);
            }
            $this->notice($class, $student, $action, 'ticket_return', $event, [
                'event_id' => $event, 'ticket_ids' => $tickets->pluck('id')->all(), 'delta' => $tickets->sum('paid_price'),
            ]);
        }
        $class->rows('wheel_events')->where('id', $event)->update([
            'status' => 'finished', 'finish_action_id' => $action, 'finished_at' => StarsClock::now(), 'updated_at' => StarsClock::now(),
        ]);

        return ['event_id' => $event] + $summary;
    }
}
