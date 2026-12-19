<?php

namespace App\Services\Stars\Lab;

use App\Models\Stars\SchoolClass;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\StarsClock;
use App\Services\Stars\WheelAdapter;
use App\Services\Stars\WheelRehearsal;
use DomainException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class Snapshots
{
    // Parents first. Keep identities, sessions, activation codes, webhook updates and queue jobs outside the rewind.
    private const TABLES = [
        'actions', 'semesters', 'wheel_events', 'exchanges', 'transactions',
        'human_terms', 'human_courses', 'human_roster', 'human_runs', 'human_revisions', 'human_grades',
        'collections', 'items', 'appearances', 'design_changes', 'discounts', 'order_lines', 'products', 'wheel_prizes',
        'product_allocations', 'chest_items', 'tickets', 'spins', 'inventory', 'profile_changes',
        'game_weeks', 'firefly_games', 'firefly_rewards', 'firefly_records',
        'achievement_progress', 'achievement_awards', 'outbox', 'notices',
    ];

    private const STUDENT_FIELDS = ['balance', 'total_earned_stars', 'notify_awards', 'notify_tickets'];

    public function __construct(private WheelAdapter $wheel, private WheelRehearsal $rehearsal)
    {
    }

    public function listing(SchoolClass $class): ?Collection
    {
        abort_unless(config('stars.lab') && $class->bot_key === 'stars_test', 404);
        if (! Schema::hasTable('stars_lab_snapshots')) {
            return null;
        }

        return $class->rows('lab_snapshots')->latest('id')->get([
            'id', 'name', 'automatic', 'created_at', 'lab_time', 'event', 'tickets', 'prizes', 'spins',
        ]);
    }

    public function apply(Request $request, array $data): void
    {
        abort_unless(config('stars.lab') === true && config('stars.bot') === 'stars_test', 404);
        $db = DB::connection();
        $test = app()->runningUnitTests() && $db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:';
        abort_unless($test || ($db->getDriverName() === 'mysql' && str_ends_with($db->getDatabaseName(), '_stars_test')
            && $db->getDatabaseName() === config('stars_lab.database')
            && $db->selectOne('SELECT DATABASE() AS db_name')->db_name === $db->getDatabaseName()), 403);
        if (! Schema::hasTable('stars_lab_snapshots')) {
            throw new DomainException('Спочатку виконай міграцію тестової бази.');
        }

        DB::transaction(function () use ($request, $data) {
            // Same class lock as the wheel, ledger, mirror, scheduler and delivery claims.
            $class = ClassAccess::teacher($request, true);
            $saves = $class->rows('lab_snapshots');
            if ($data['operation'] === 'save') {
                $this->capture($class, $data['name']);

                return;
            }
            $save = $saves->lockForUpdate()->find($data['snapshot_id']) ?? abort(404);
            if ($data['operation'] === 'delete') {
                $saves->where('id', $save->id)->delete();

                return;
            }

            if ($this->rehearsal->current($class)) {
                throw new DomainException('Спочатку заверши репетицію колеса. Її тимчасовий стан зберігається окремо.');
            }
            if ($class->rows('outbox')->where('status', 'sending')->lockForUpdate()->first()) {
                throw new DomainException('Бот зараз надсилає повідомлення. Зачекай хвилину й повтори відновлення.');
            }
            $state = $this->decode($save, $class);
            // Keep one undo point, including when restoring the previous undo itself.
            $class->rows('lab_snapshots')->where('automatic', true)->delete();
            $this->capture($class, 'Перед останнім відновленням', true);
            $this->replace($class, $state);
        }, 3);
    }

    private function signature(SchoolClass $class): string
    {
        $migrations = DB::table('migrations')->where('migration', 'like', '%stars%')->orderBy('migration')->pluck('migration')->all();

        return hash('sha256', serialize([1, $class->class_id, $class->bot_key, $migrations, self::TABLES, self::STUDENT_FIELDS]));
    }

    private function capture(SchoolClass $class, string $name, bool $automatic = false): void
    {
        $students = $class->rows('students')->orderBy('id')->get(['id', ...self::STUDENT_FIELDS])->keyBy('id')
            ->map(fn ($row) => array_diff_key((array) $row, ['id' => true]))->all();
        abort_unless($students, 409);
        $tables = [];
        foreach (self::TABLES as $table) {
            $tables[$table] = $class->rows($table)->orderBy($table === 'product_allocations' ? 'prize_id' : 'id')
                ->get()->map(fn ($row) => (array) $row)->all();
        }
        $event = $class->rows('wheel_events')->orderByRaw("CASE status WHEN 'live' THEN 0 ELSE 1 END")->latest('id')->first();
        $now = StarsClock::now();
        $state = compact('students', 'tables') + ['schema' => $this->signature($class),
            'roster_version' => $class->roster_version, 'time' => $now->timestamp];
        // The ledger and actions contain raw BINARY(32) fields. Preserve them byte for byte.
        $payload = Crypt::encryptString(gzencode(serialize($state), 4));
        $class->rows('lab_snapshots')->insert([
            'class_id' => $class->class_id, 'name' => $name, 'automatic' => $automatic,
            'created_at' => now('UTC'), 'lab_time' => $now, 'event' => $event?->name,
            'tickets' => $class->rows('tickets')->where('event_id', $event?->id)->count(),
            'prizes' => $event ? $this->wheel->stock($class, $event->id)->sum('quantity') : 0,
            'spins' => $class->rows('spins')->where('event_id', $event?->id)->count(), 'payload' => $payload,
        ]);
    }

    private function decode(object $save, SchoolClass $class): array
    {
        try {
            $state = unserialize(gzdecode(Crypt::decryptString($save->payload)), ['allowed_classes' => false]);
        } catch (DecryptException|\ErrorException|\TypeError $e) {
            throw new DomainException('Не вдалося прочитати збереження. Перевір ключ стенда та цілісність даних.');
        }
        if (($state['schema'] ?? null) !== $this->signature($class)
            || array_keys($state['tables'] ?? []) !== self::TABLES
            || array_keys($state['students'] ?? []) !== $class->rows('students')->orderBy('id')->pluck('id')->all()) {
            throw new DomainException('Схема бази або склад тестового класу змінилися. Відновлення зупинено.');
        }
        foreach ($state['tables'] as $rows) {
            foreach ($rows as $row) {
                abort_unless($row['class_id'] === $class->class_id, 409);
            }
        }

        return $state;
    }

    private function replace(SchoolClass $class, array $state): void
    {
        // Break the two nullable self-references without disabling FK checks or resetting auto-increment.
        $class->rows('transactions')->whereNotNull('origin_id')->update(['origin_id' => null]);
        $class->rows('human_revisions')->whereNotNull('previous_id')->update(['previous_id' => null]);
        foreach (array_reverse(self::TABLES) as $table) {
            $class->rows($table)->delete();
        }
        foreach (self::TABLES as $table) {
            foreach (array_chunk($state['tables'][$table], 30) as $rows) {
                $class->rows($table)->insert($rows);
            }
        }
        foreach ($state['students'] as $id => $fields) {
            $class->rows('students')->where('id', $id)->update(array_intersect_key($fields, array_flip(self::STUDENT_FIELDS)));
        }
        $class->forceFill(['roster_version' => $state['roster_version']])->save();

        // A queued job only claims a ready outbox row. Never replay old Telegram deliveries.
        $waiting = $class->rows('outbox')->whereIn('status', ['ready', 'sending']);
        $class->rows('notices')->whereNull('suppressed_at')->where(fn ($q) => $q->whereNull('outbox_id')
            ->orWhereIn('outbox_id', (clone $waiting)->select('id')))->update(['suppressed_at' => now('UTC')]);
        $waiting->update(['status' => 'cancelled', 'lease_until' => null]);

        $offset = $state['time'] - now('UTC')->timestamp;
        DB::afterCommit(function () use ($offset) {
            if (! Cache::forever('stars.lab.offset', $offset)) {
                throw new DomainException('Дані відновлено, але час стенда не оновився. Встанови його вручну.');
            }
        });
    }
}
