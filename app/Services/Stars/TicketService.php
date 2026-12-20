<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\Design\Artwork;
use Illuminate\Http\Request;

final class TicketService
{
    public function __construct(private LedgerService $ledger)
    {
    }

    public function buy(Request $request, int $exchange): array
    {
        $data = $request->validate([
            'quantity' => 'required|integer|min:1|max:2147483647',
            'version' => 'required|integer|min:1', 'ticket_price' => 'required|integer|min:1',
        ]);
        $data = array_map('intval', $data) + ['exchange_id' => $exchange];
        $result = Actions::run($request, 'ticket', $data, function (SchoolClass $class, $action, $digest, $owner) use ($data, $exchange) {
            return $this->purchase($class, $action, $owner, $data, $exchange);
        });
        // A late request commits the rollover, even when it is the first request after close.
        abort_if(isset($result['closed']), 409);

        return $result;
    }

    public function purchase(SchoolClass $class, int $action, object $owner, array $data, int $exchange): array
    {
        SemesterService::current($class, true);
        $window = $class->rows('exchanges')->lockForUpdate()->find($exchange) ?? abort(404);
        $student = $class->activeStudents()->lockForUpdate()->find($owner->id) ?? abort(403);
        $period = SemesterService::current($class, true);
        if (! $period->open || $period->window->id !== $exchange) {
            return ['closed' => true];
        }
        abort_unless($window->version === $data['version'] && $window->ticket_price === $data['ticket_price']
            && ! SemesterService::drawing($class, $student->id), 409);
        $event = $window->event_id;
        $first = 1 + $class->rows('tickets')->where('event_id', $event)->max('ticket_no');
        $total = $data['quantity'] * $window->ticket_price;
        $tx = $this->ledger->post($class, $action, $period, $student, 'ticket', -$total,
            ['version' => 1, 'event_id' => $event, 'first' => $first, 'quantity' => $data['quantity'], 'price' => $window->ticket_price], 'Квитки на Колесо');
        if (! $tx) {
            return ['closed' => true];
        }
        $common = $class->fields() + ['event_id' => $event, 'student_id' => $student->id, 'transaction_id' => $tx,
            'paid_price' => $window->ticket_price, 'status' => 'issued', 'purchased_at' => $class->rows('transactions')->where('id', $tx)->value('posted_at')];
        $tickets = [];
        for ($i = 0; $i < $data['quantity']; $i++) {
            $id = $class->rows('tickets')->insertGetId($common + ['batch_no' => $i + 1, 'ticket_no' => $first + $i]);
            $tickets[] = ['id' => $id, 'number' => $first + $i];
        }

        return ['tickets' => $tickets, 'total' => $total, 'transaction_id' => $tx];
    }

    public function history(SchoolClass $class, object $student): array
    {
        $period = SemesterService::current($class);
        $window = $period->window;
        $offer = null;
        if ($window && $window->status === 'scheduled') {
            $event = $class->rows('wheel_events')->find($window->event_id);
            $offer = ['id' => $window->id, 'event_id' => $event->id, 'event' => $event->name,
                'event_at' => ($event->wheel_starts_at ?? $window->closes_at).'Z',
                'version' => $window->version, 'ticket_price' => $window->ticket_price, 'closes_at' => $window->closes_at.'Z',
                'opens_at' => $window->opens_at.'Z', 'open' => $period->open,
                'count' => $class->rows('tickets')->where('student_id', $student->id)->where('event_id', $window->event_id)->where('status', 'issued')->count(),
                'available' => intdiv(SemesterService::balance($class, $student, $period)['available'], $window->ticket_price)];
        }
        // The semester switches at close. Keep the previous event visible until the teacher finishes it.
        $events = $class->rows('wheel_events')->get()->keyBy('id');
        $pending = null;
        $closed = $class->rows('exchanges')->where('status', 'closed')
            ->whereIn('event_id', $events->whereIn('status', ['planned', 'live'])->keys())->latest('closes_at')->first();
        if ($closed) {
            $event = $events[$closed->event_id];
            $pending = ['event' => $event->name, 'event_id' => $event->id, 'open' => false, 'closed' => true,
                'event_at' => ($event->wheel_starts_at ?? $closed->closes_at).'Z', 'closes_at' => $closed->closes_at.'Z',
                'count' => $class->rows('tickets')->where(['student_id' => $student->id, 'event_id' => $event->id])
                    ->whereNotIn('status', ['refunded', 'voided'])->count()];
        }
        $spins = $class->rows('spins')->where('student_id', $student->id)->whereNotNull('shown_at')->get()->keyBy('ticket_id');
        $rows = $class->rows('tickets')->where('student_id', $student->id)->latest('id')->get();
        $refunds = $class->rows('transactions')->where('student_id', $student->id)
            ->whereIn('id', $rows->pluck('refund_id')->filter())->pluck('delta', 'id');
        $art = $class->rows('items')->whereIn('id', $spins->pluck('item_id')->filter())->pluck('asset_path', 'id');
        $products = $class->rows('wheel_prizes')->whereIn('id', $spins->pluck('prize_id'))
            ->where('kind', 'physical')->pluck('native_prize_key', 'id');
        $images = $class->rows('products')->whereIn('id', $products->values())->pluck('image_path', 'id');
        $tickets = [];
        foreach ($rows as $ticket) {
            $spin = $spins->get($ticket->id);
            $result = $spin ? json_decode($spin->result_json, true) : [];
            $image = $spin?->item_id ? $art->get($spin->item_id) : $images->get($products->get($spin?->prize_id));
            $tickets[] = ['event' => $events[$ticket->event_id]->name, 'event_id' => $ticket->event_id, 'number' => $ticket->ticket_no,
                'kind' => $result['kind'] ?? null, 'asset' => $result['thumbnail'] ?? Artwork::url($image), 'refund' => $refunds->get($ticket->refund_id),
                'purchase_id' => $ticket->transaction_id, 'refund_id' => $ticket->refund_id, 'reward_id' => $spin?->transaction_id,
                'status' => in_array($ticket->status, ['current', 'next']) ? 'issued' : $ticket->status,
                'price' => $ticket->paid_price, 'date' => $ticket->purchased_at.'Z',
                'spin_id' => $spin?->id, 'prize' => $result['label'] ?? null,
                'claimed' => (bool) $spin?->claimed_at] + array_intersect_key($result, ['unit' => true, 'short_name' => true]);
        }

        return compact('offer', 'tickets', 'pending');
    }

    public function cancel(Request $request, int $event, int $ticket): array
    {
        $reason = $request->validate(['reason' => 'required|string|max:400'])['reason'];

        return Actions::run($request, 'ticket.void', compact('event', 'ticket', 'reason'), function ($class, $action) use ($event, $ticket, $reason) {
            $period = SemesterService::current($class, true);
            $row = $class->rows('wheel_events')->lockForUpdate()->find($event) ?? abort(404);
            abort_unless($row->status === 'planned', 409);
            $query = $class->rows('tickets')->where('event_id', $event)->where('id', $ticket);
            $student = $class->activeStudents()->lockForUpdate()->find($query->value('student_id')) ?? abort(404);
            $entry = $query->lockForUpdate()->first();
            abort_unless($entry->status === 'issued', 409);

            return ['transaction_id' => $this->refund($class, $action, $period, $row->semester_id, $student, $entry, $reason)];
        });
    }

    public function refund(SchoolClass $class, int $action, object $period, int $limit, object $student, object $ticket, ?string $reason = null): int
    {
        $tx = $this->ledger->post($class, $action, $period, $student, $reason !== null ? 'ticket_void' : 'ticket_return',
            $ticket->paid_price, ['version' => 1, 'ticket_id' => $ticket->id, 'event_id' => $ticket->event_id, 'limit_semester_id' => $limit],
            $reason ?? 'Повернення за квиток №'.$ticket->ticket_no, $ticket->transaction_id);
        $class->rows('tickets')->where('id', $ticket->id)->update(['status' => $reason !== null ? 'voided' : 'refunded',
            'refund_id' => $tx, 'updated_at' => StarsClock::now()]);

        return $tx;
    }
}
