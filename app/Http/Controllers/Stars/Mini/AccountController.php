<?php

namespace App\Http\Controllers\Stars\Mini;

use App\Services\Stars\Access\MiniSession;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\SemesterService;
use Illuminate\Http\Request;

final class AccountController
{
    public function __construct(private MiniSession $sessions)
    {
    }

    public function app()
    {
        return view('stars.mini.app');
    }

    public function session(Request $request)
    {
        return $this->sessions->issue($request);
    }

    public function me(Request $request)
    {
        $class = ClassAccess::current();
        $owner = $this->sessions->owner($request, $class);

        return SemesterService::balance($class, $owner) + [
            'name' => $owner->display_name, 'class' => $class->name, 'published' => (bool) $class->term()->published_at,
            'semester' => SemesterService::current($class)->id,
            'semesters' => $class->rows('semesters')->latest('starts_at')->get(['id', 'name']),
        ];
    }

    public function history(Request $request)
    {
        $class = ClassAccess::current();
        $owner = $this->sessions->owner($request, $class);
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
    }
}
