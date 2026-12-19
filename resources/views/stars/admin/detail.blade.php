@foreach($detail['subjects'] ?? [] as $subject)
    <p class="py-1">
        <strong>{{ $subject['title'] }} {{ $subject['subgroup'] }}</strong>
        @if($subject['previous_marks']) {{ implode(' → ', $subject['previous_marks']) }} ⇒ @endif
        {{ implode(' → ', array_map(fn($m) => $m ?? '–', $subject['marks'])) ?: 'порожньо' }}
        · за оцінки {{ $subject['base'] }} ({{ sprintf('%+d', $subject['base_diff']) }})
        · прогрес {{ $subject['progress'] }} ({{ sprintf('%+d', $subject['progress_diff']) }})
    </p>
@endforeach
@foreach($detail['excluded'] ?? [] as $subject)
    <p>{{ $subject['title'] }} · вилучено {{ $subject['delta'] }}</p>
@endforeach
@if(isset($detail['streak']))<p>Серія {{ $detail['streak'] }} ({{ sprintf('%+d', $detail['streak_diff']) }})</p>@endif
