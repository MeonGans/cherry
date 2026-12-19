<?php

namespace App\Http\Controllers\Stars\Mini;

use App\Services\Stars\Access\MiniSession;
use App\Services\Stars\Actions;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\Design\Appearance;
use App\Services\Stars\Design\Classmates;
use App\Services\Stars\Fireflies;
use App\Services\Stars\GameWeek;
use App\Services\Stars\Profile;
use App\Services\Stars\Scheduling\Outbox;
use App\Services\Stars\SemesterService;
use App\Services\Stars\Shop;
use App\Services\Stars\StarsClock;
use App\Services\Stars\TicketService;
use App\Services\Stars\WheelRehearsal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AccountController
{
    public function __construct(private MiniSession $sessions)
    {
    }

    public function app()
    {
        if (config('stars.lab') && view()->exists('stars.mini.preview')) {
            return view('stars.mini.preview');
        }

        return view('stars.mini.app');
    }

    public function session(Request $request)
    {
        return $this->sessions->issue($request);
    }

    private function read(Request $request, callable $load)
    {
        $class = ClassAccess::current();
        $this->sessions->owner($request, $class);
        if (! $request->routeIs('stars.mini.classmates', 'stars.mini.preview')) {
            SemesterService::ensureCurrent();
        }

        return DB::transaction(function () use ($class, $request, $load) {
            $owner = $this->sessions->owner($request, $class);
            if (SemesterService::drawing($class, $owner->id)) {
                return ['drawing' => true, 'message' => 'Триває розіграш'];
            }

            return $load($class, $owner);
        });
    }

    public function buy(Request $request, int $exchange, TicketService $tickets)
    {
        $this->sessions->owner($request, ClassAccess::current());

        return $tickets->buy($request, $exchange);
    }

    public function tickets(Request $request, TicketService $tickets, WheelRehearsal $rehearsal)
    {
        return $this->read($request, fn ($class, $owner) => $tickets->history($class, $owner)
            + $rehearsal->studentView($class, $owner->id));
    }

    public function classmates(Request $request, Classmates $profiles, ?string $key = null)
    {
        return $this->read($request, fn ($class, $owner) => $profiles->read($class, $owner, $key, $request->routeIs('stars.mini.preview')));
    }

    private function lastCredit($class, int $student): ?array
    {
        $row = $class->rows('transactions')->where('student_id', $student)->where('earned_delta', '>', 0)
            ->latest('id')->first(['id', 'kind', 'note', 'delta', 'detail_json']);
        if (! $row) {
            return null;
        }
        $credit = ['id' => $row->id, 'note' => $row->note, 'delta' => $row->delta];
        if (str_starts_with($row->kind, 'human')) {
            $subjects = collect(json_decode($row->detail_json, true)['subjects'] ?? [])
                ->filter(fn ($s) => $s['base_diff'] + $s['progress_diff'] > 0);
            if ($subjects->count() === 1) {
                $subject = $subjects->first();
                $credit['subject'] = $subject['title'];
                $marks = $subject['marks'];
                if (count($marks) === count($subject['previous_marks']) + 1
                    && array_slice($marks, 0, -1) === $subject['previous_marks']) {
                    $credit['mark'] = end($marks);
                }
            }
        }

        return $credit;
    }

    public function me(Request $request)
    {
        return $this->read($request, fn ($class, $owner) => SemesterService::balance($class, $owner) + [
            'name' => $owner->display_name, 'class' => $class->name, 'published' => (bool) $class->term()->published_at,
            'first_name' => Classmates::firstName($owner), 'preferences_key' => Classmates::key($class, $owner->id, 'preferences'),
            'appearance' => Appearance::current($class, $owner),
            'last_credit' => $this->lastCredit($class, $owner->id),
            'semester' => SemesterService::current($class)->id,
            'semesters' => $class->rows('semesters')->latest('starts_at')->get(['id', 'name']),
        ]);
    }

    public function profile(Request $request)
    {
        return DB::transaction(function () use ($request) {
            $class = ClassAccess::current(true);
            $owner = $this->sessions->owner($request, $class);
            abort_if(StarsClock::resume(), 503);
            if (SemesterService::drawing($class, $owner->id)) {
                return ['drawing' => true, 'message' => 'Триває розіграш'];
            }
            Profile::initialize($class, $owner->id);
            $week = GameWeek::activate($class);
            $awards = $class->rows('notices')->where('student_id', $owner->id)->whereNull('seen_at')->where('visible_at', '<=', StarsClock::now())
                ->whereIn('kind', ['wheel_claim', 'award'])->get()->map(function ($row) {
                    $data = json_decode($row->data_json, true);

                    return ['id' => $row->id, 'label' => $data['label'] ?? 'Нова нагорода', 'spin_id' => $data['spin_id'] ?? null];
                });

            return Shop::catalog($class, $owner) + ['earned' => $owner->total_earned_stars,
                'notifications' => ['notify_awards' => (bool) $owner->notify_awards, 'notify_tickets' => (bool) $owner->notify_tickets],
                'awards' => $awards, 'game' => Fireflies::info($class, $owner, $week)];
        }, 3);
    }

    public function save(Request $request, Profile $profile)
    {
        return $profile->save($request);
    }

    public function purchase(Request $request, Shop $shop)
    {
        return $shop->buy($request);
    }

    public function settings(Request $request)
    {
        $data = $request->validate(['notify_awards' => 'required|boolean', 'notify_tickets' => 'required|boolean']);

        return Actions::run($request, 'notifications', $data, function ($class, $action, $digest, $student) use ($data) {
            Outbox::preferences($class, $student->id, $data);

            return $data;
        });
    }

    public function seen(Request $request, int $notice)
    {
        return Actions::run($request, 'notice.seen', [$notice], function ($class, $action, $digest, $student) use ($notice) {
            $query = $class->rows('notices')->where(['student_id' => $student->id, 'id' => $notice])->whereIn('kind', ['wheel_claim', 'award'])
                ->where('visible_at', '<=', StarsClock::now());
            abort_unless($query->exists(), 404);
            $query->whereNull('seen_at')->update(['seen_at' => StarsClock::now(), 'updated_at' => StarsClock::now()]);

            return ['seen' => true];
        });
    }

    public function start(Request $request, Fireflies $game)
    {
        return $game->play($request);
    }

    public function answer(Request $request, int $game, Fireflies $service)
    {
        return $service->play($request, $game, $request->routeIs('stars.mini.exit'));
    }

    public function history(Request $request)
    {
        return $this->read($request, function ($class, $owner) use ($request) {
            $query = $class->rows('transactions')->where('student_id', $owner->id);
            if ($request->has('transaction_id')) {
                $query->where('id', $request->integer('transaction_id'));
                abort_unless($query->exists(), 404);
            } elseif ($request->query('semester') !== 'all') {
                $query->where('semester_id', $request->integer('semester', SemesterService::current($class)->id));
            }
            $items = [];
            foreach ($query->latest('id')->get() as $entry) {
                $detail = json_decode($entry->detail_json, true);
                $items[] = [
                    'id' => $entry->id, 'semester' => $entry->semester_id, 'date' => $entry->posted_at.'Z', 'kind' => $entry->kind,
                    'note' => $entry->note, 'delta' => $entry->delta, 'before' => $entry->balance_after - $entry->delta,
                    'after' => $entry->balance_after, 'origin_id' => $entry->origin_id, 'detail' => $detail,
                ];
            }

            return ['items' => $items];
        });
    }
}
