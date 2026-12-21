<?php

namespace App\Http\Controllers\Stars\Wheel;

use App\Models\Stars\Product;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\ExchangeService;
use App\Services\Stars\SemesterService;
use App\Services\Stars\StarsClock;
use App\Services\Stars\TicketService;
use App\Services\Stars\WheelAdapter;
use App\Services\Stars\WheelService;
use Illuminate\Http\Request;

final class WheelController
{
    public function __construct(private WheelService $wheel, private WheelAdapter $adapter)
    {
    }

    public function index(Request $request)
    {
        $class = ClassAccess::teacher($request);
        SemesterService::ensureCurrent();
        $period = SemesterService::current($class);
        $events = $class->rows('wheel_events')->latest('id')->get();
        $event = $request->has('event') ? $events->firstWhere('id', $request->integer('event')) ?? abort(404) :
            ($events->firstWhere('status', 'live') ?? $events->first());
        $id = $event?->id;
        $window = $class->rows('exchanges')->where('event_id', $id)->first();
        $editable = $event?->semester_id === $period->id && (! $window || $window->status === 'draft'
            || ($window->status === 'scheduled' && StarsClock::now()->format('Y-m-d H:i:s.u') < $window->opens_at));
        $settings = $request->routeIs('stars.settings');
        $data = compact('class', 'events', 'event', 'period', 'window', 'editable', 'settings');
        if ($id && ! $settings) {
            $tickets = $class->rows('tickets')->where('event_id', $id)->orderBy('draw_order')->orderBy('id')->get()->keyBy('id');
            $spins = $class->rows('spins')->where('event_id', $id)->get()->keyBy('ticket_id');
            $stock = $this->adapter->stock($class, $id)->keyBy(fn ($p) => $p->stock_key ?? $p->prize_key);
            $students = $class->rows('students')->orderBy('full_name')->get(['id', 'public_alias', 'full_name']);
            $data += compact('tickets', 'spins', 'stock') + [
                'names' => $students->pluck('public_alias', 'id'),
                'claimNames' => $students->pluck('full_name', 'id'),
                'handover' => $spins->whereNotNull('shown_at')->whereNull('claimed_at')->groupBy('student_id'),
                'preview' => $this->wheel->preview($class, $id, $spins),
                'capacity' => $this->adapter->capacity($class, $id, $stock, $tickets),
                'products' => Product::catalog($class)->get(),
                'series' => $this->adapter->series($class, $id)->get(),
                'selected' => $class->rows('chest_items')->where('event_id', $id)->pluck('item_id'),
            ];
        }

        return view('stars.admin.wheel', $data);
    }

    private function done(Request $request, array $result, ?int $event = null)
    {
        if ($request->expectsJson()) {
            return response()->json($result);
        }
        $message = $result['warning'] ?? 'Зміни збережено.';
        if (isset($result['claimed_count'])) {
            $message = $request->route('command') === 'finish' ? 'Подію завершено. ' : '';
            $message .= "Вручено призів · {$result['claimed_count']}. Учнів · {$result['student_count']}.";
            if ($result['claimed_count']) {
                $message .= $result['notify'] ? ' Сповіщення за налаштуваннями учнів.' : ' Без сповіщень про вручення.';
            }
        }

        return redirect()->route($request->input('from') === 'settings' ? 'stars.settings' : 'stars.wheel', ['event' => $event ?? $result['event_id']])
                ->with('success', $message);
    }

    public function create(Request $request, ExchangeService $service)
    {
        return $this->done($request, $service->create($request));
    }

    public function reminder(Request $request)
    {
        ClassAccess::teacher($request);
        $data = $request->validate(['closes_at' => 'required|date_format:Y-m-d\TH:i']);
        $close = \Carbon\CarbonImmutable::parse($data['closes_at'], StarsClock::kyiv());

        return ['local' => ExchangeService::reminder($close)->setTimezone(StarsClock::kyiv())->format('Y-m-d\TH:i')];
    }

    public function exchange(Request $request, int $event, ExchangeService $service)
    {
        return $this->done($request, $service->save($request, $event));
    }

    public function prizes(Request $request, int $event)
    {
        return $this->done($request, $this->adapter->save($request, $event));
    }

    public function cancel(Request $request, int $event, int $ticket, TicketService $tickets)
    {
        return $this->done($request, $tickets->cancel($request, $event, $ticket), $event);
    }

    public function preview(Request $request, int $event)
    {
        $class = ClassAccess::teacher($request);
        abort_unless($class->rows('wheel_events')->find($event), 404);

        return $this->wheel->preview($class, $event);
    }

    public function command(Request $request, int $event, string $command)
    {
        return $this->done($request, $this->wheel->command($request, $event, $command));
    }

    public function claim(Request $request, int $spin)
    {
        return $this->done($request, $this->wheel->claim($request, $spin));
    }

    public function claimMany(Request $request, int $event)
    {
        return $this->done($request, $this->wheel->claimMany($request, $event));
    }
}
