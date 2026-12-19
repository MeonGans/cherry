<?php

namespace App\Jobs;

use App\Services\Stars\ClassAccess;
use App\Services\Stars\Scheduling\Message;
use App\Services\Stars\Scheduling\Outbox;
use App\Services\Stars\SemesterService;
use App\Services\Stars\StarsClock;
use App\Services\Stars\TelegramClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\DB;

final class StarsDelivery implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable,Queueable;

    public int $uniqueFor = 120;

    public int $timeout = 20;

    public int $tries = 1;

    public function __construct(public int $id)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->id;
    }

    private function claim(): ?array
    {
        $class = ClassAccess::current(true);
        $query = $class->rows('outbox')->where('id', $this->id)->where('status', 'ready');
        $box = (clone $query)->lockForUpdate()->first();
        $now = StarsClock::now();
        if (! $box || $box->due_at > $now->format('Y-m-d H:i:s.u')) {
            return null;
        }
        $student = $class->activeStudents()->lockForUpdate()->find($box->student_id);
        $allowed = $student && $student->telegram_id && $student->activated_at &&
            ($box->kind === 'remind' ? $student->notify_tickets : $student->notify_awards);
        if ($allowed && (! $box->expires_at || $now->lt($box->expires_at))) {
            if (Outbox::quiet($now->setTimezone(StarsClock::kyiv())) || SemesterService::drawing($class, $student->id)) {
                return null;
            }
            $body = Message::build($class, $student, $box);
        }
        if (empty($body)) {
            $query->update(['status' => 'cancelled', 'updated_at' => $now]);

            return null;
        }
        $query->update(['status' => 'sending', 'lease_until' => $now->addSeconds(45), 'updated_at' => $now, 'attempts' => $box->attempts + 1]);

        return [$class, $box, $body];
    }

    public function handle(TelegramClient $telegram): void
    {
        if (! Outbox::enabled() || ! config('stars.token') || DB::transactionLevel()) {
            return;
        }
        $claim = DB::transaction(fn () => $this->claim(), 3);
        if (! $claim) {
            return;
        }
        [$class,$box,$body] = $claim;
        $now = StarsClock::now();
        if (Outbox::quiet($now->setTimezone(StarsClock::kyiv())) || ($box->expires_at && $now->gte($box->expires_at))) {
            $result = ['status' => $box->expires_at ? 'cancelled' : 'ready'];
        } else {
            $result = $telegram->deliver($body);
        }
        $now = StarsClock::now();
        if (isset($result['retry'])) {
            $due = $now->addSeconds($result['retry']);
            unset($result['retry']);
            if ($box->expires_at && $due->gte($box->expires_at)) {
                $result['status'] = 'cancelled';
            }
            $result['due_at'] = $due;
        }
        if ($result['status'] === 'sent') {
            $result['sent_at'] = $now;
        }
        $class->rows('outbox')->where(['id' => $this->id, 'status' => 'sending'])->update($result + ['lease_until' => null, 'updated_at' => $now, 'error_code' => null]);
    }
}
