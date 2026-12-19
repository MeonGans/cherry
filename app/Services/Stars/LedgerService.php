<?php

namespace App\Services\Stars;

use App\Models\Stars\SchoolClass;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class LedgerService
{
    public function grant(Request $request): array
    {
        $data = $request->validate([
            'students' => 'required|array|min:1|max:100', 'students.*' => 'integer|min:1|distinct',
            'amount' => 'required|integer|between:-1000000,1000000|not_in:0', 'note' => 'required|string|max:500', 'confirmed' => 'accepted',
        ]);
        $ids = array_map('intval', $data['students']);
        sort($ids);
        $amount = (int) $data['amount'];
        abort_if($amount === 0, 422);
        $note = $data['note'];

        return Actions::run($request, 'manual', compact('ids', 'amount', 'note'), function ($class, $action) use ($ids, $amount, $note) {
            abort_unless($class->term()->published_at, 409);
            $period = SemesterService::current($class, true);
            $students = $class->activeStudents()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            abort_unless(count($ids) === $students->count(), 404);
            foreach ($students as $student) {
                $this->post($class, $action, $period, $student, 'manual', $amount, ['version' => 1], $note);
            }

            return ['count' => count($ids), 'total' => count($ids) * $amount];
        });
    }

    // Caller holds the class, period and student locks in this transaction.
    public function post(SchoolClass $class, int $action, object $period, object $student, string $kind, int $delta, array $detail, ?string $note = null, ?int $origin = null): ?int
    {
        if ($delta === 0) {
            return null;
        }
        abort_unless(DB::transactionLevel() && $class->class_id === $student->class_id && $student->is_active
            && in_array($kind, ['manual', 'human', 'human_adjust', 'ticket', 'ticket_void', 'ticket_return', 'wheel_stars', 'shop', 'shop_return', 'firefly'], true)
            && (in_array($kind, ['manual', 'human_adjust'], true) || (in_array($kind, ['ticket', 'shop'], true) ? $delta < 0 : $delta > 0)), 409);
        $id = $student->id;
        if ($delta < 0) {
            $totals = DB::table('stars_transactions')->where('student_id', $id)
                ->selectRaw('SUM(delta) as balance, SUM(earned_delta) as earned')->first();
            abort_if((int) $totals->balance !== $student->balance || (int) $totals->earned !== $student->total_earned_stars, 409);
        }
        $balance = $student->balance + $delta;
        $shop = in_array($kind, ['shop', 'shop_return'], true);
        abort_if($kind === 'shop' && $balance < 0, 409);
        // A manual debit adjusts the balance and ticket limit, preserving lifetime earnings.
        $earnedDelta = $shop || ($kind === 'manual' && $delta < 0) || in_array($kind, ['ticket', 'ticket_return', 'ticket_void'], true) ? 0 : $delta;
        $earned = $student->total_earned_stars + $earnedDelta;
        abort_if($earned < 0, 409);
        $key = match ($kind) {
            'manual', 'ticket', 'shop', 'shop_return' => "$kind/$action/$id",
            'firefly' => 'firefly/'.$detail['week_id'].'/'.$id,
            'human', 'human_adjust' => 'human/'.$detail['revision_id'],
            default => $kind.'/'.$detail['ticket_id'],
        };
        $available = $kind === 'ticket' ? SemesterService::balance($class, $student, $period)['available'] : null;
        $now = StarsClock::now();
        if ($period->window?->status === 'scheduled' && $now->format('Y-m-d H:i:s.u') >= $period->window->closes_at) {
            $period = SemesterService::current($class, true);
            if ($kind === 'ticket') {
                return null;
            }
        }
        abort_if($kind === 'ticket' && -$delta > $available, 409);
        $tx = $class->rows('transactions')->insertGetId([
            'class_id' => $class->class_id, 'student_id' => $id, 'action_id' => $action, 'kind' => $kind,
            'business_key' => hash('sha256', $key, true), 'delta' => $delta, 'earned_delta' => $earnedDelta, 'limit_delta' => $shop ? 0 : $delta,
            'semester_id' => $period->id, 'limit_semester_id' => $detail['limit_semester_id'] ?? $period->id, 'balance_after' => $balance,
            'earned_after' => $earned, 'origin_id' => $origin, 'note' => $note,
            'detail_json' => json_encode($detail, JSON_THROW_ON_ERROR), 'posted_at' => $now, 'created_at' => $now,
        ]);
        $class->rows('students')->where('id', $id)->update(['balance' => $balance, 'total_earned_stars' => $earned, 'updated_at' => $now]);
        $student->balance = $balance;
        $student->total_earned_stars = $earned;
        // Announce prizes on claim and group event refunds per owner.
        if ($earnedDelta) {
            Progress::refresh($class, $id, 'earned');
        }
        if (in_array($kind, ['wheel_stars', 'ticket_return', 'shop', 'firefly'], true)) {
            return $tx;
        }
        $class->rows('notices')->insert($class->fields() + [
            'student_id' => $id, 'action_id' => $action, 'kind' => $kind, 'notice_key' => hash('sha256', $key, true),
            'data_json' => json_encode(['transaction_id' => $tx, 'delta' => $delta, 'before_activation' => ! $student->activated_at], JSON_THROW_ON_ERROR), 'visible_at' => $now,
        ]);

        return $tx;
    }
}
