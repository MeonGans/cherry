<?php

namespace App\Http\Controllers\Stars\Wheel;

use App\Services\FortuneReel;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\WheelAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProjectorController
{
    public function state(Request $request, int $event): array
    {
        $class = ClassAccess::teacher($request);

        return DB::transaction(function () use ($class, $event) {
            $row = $class->rows('wheel_events')->find($event) ?? abort(404);
            $spin = $class->rows('spins')->where('event_id', $event)->whereNull('shown_at')->first(['ticket_id', 'result_json']);
            $queue = $class->rows('tickets')->where('event_id', $event);
            $public = function ($ticket) use ($class) {
                return $ticket ? ['number' => $ticket->ticket_no, 'alias' => $class->rows('students')->where('id', $ticket->student_id)->value('public_alias')] : null;
            };
            $result = null;
            if ($spin) {
                $saved = json_decode($spin->result_json, true, flags: JSON_THROW_ON_ERROR);
                $result = ['label' => $saved['label'], 'target' => $saved['target'],
                    'sectors' => WheelAdapter::projectorSectors($saved['sectors'])] + array_intersect_key($saved, ['unit' => true]);
            }

            return [
                'current' => $public($spin ? (clone $queue)->find($spin->ticket_id) : (clone $queue)->where('status', 'current')->first()),
                'next' => $public($queue->where('status', 'next')->first()),
                'finished' => $row->status === 'finished', 'result' => $result,
            ];
        });
    }

    public function screen(Request $request, int $event, FortuneReel $reel)
    {
        return self::render($this->state($request, $event), route('stars.state', $event), $reel);
    }

    public static function render(array $screen, string $stateUrl, FortuneReel $reel)
    {
        $result = $screen['result'];
        $target = $result['target'] ?? FortuneReel::TARGET_START_INDEX;

        return view('fortune-two', [
            'screen' => $screen, 'stateUrl' => $stateUrl, 'selectedCount' => 1,
            'canSpin' => (bool) $result, 'visibleSlots' => FortuneReel::VISIBLE_SLOTS, 'targetStartIndex' => $target,
            'arrowSlotIndexes' => $reel->arrowSlotIndexes(1), 'reelItems' => $result['sectors'] ?? [],
            'prizes' => collect($result ? [['name' => $result['label'], 'image_url' => $result['sectors'][$target]['image_url']]] : []),
        ]);
    }
}
