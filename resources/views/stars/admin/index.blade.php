@extends('stars.admin.layout')
@section('content')
@php
    $activated = $students->whereNotNull('activated_at')->count();
    $local = fn ($time) => \Carbon\CarbonImmutable::parse($time, 'UTC')->tz(\App\Services\Stars\StarsClock::kyiv())->format('d.m.Y · H:i');
@endphp
<div class="flex items-center justify-between gap-2">
    <h2>{{ $class->name }} · {{ $term->term_no }} семестр</h2>
    <span class="muted">{{ $term->year_start }}/{{ $term->year_start+1 }} · Час за Києвом</span>
</div>
<div class="metrics">
    <a href="{{ route('stars.students') }}" class="metric">Активація учнів
        <b>{{ $activated }} / {{ $students->count() }}</b>
        <progress aria-label="Активація" value="{{ $activated }}" max="{{ max(1,$students->count()) }}"></progress>
    </a>
    <a href="{{ route('stars.ledger') }}" class="metric gold">Баланс класу
        <b>{{ number_format($students->sum('balance'),0,',',' ') }} ★</b>Історія операцій →
    </a>
    <a href="{{ route('stars.wheel', ['event'=>$wheel?->id]) }}" class="metric">Квитки
        <b>{{ $wheel->sold ?? 0 }}</b>{{ $wheel?->exchange ? 'Ціна · '.$wheel->exchange->ticket_price.' ★' : 'Обмін не задано' }}
    </a>
    <a href="{{ route('stars.ledger') }}" class="metric">Рішення вчителя
        <b>{{ $pending }}</b>Перерахунки HUMAN →
    </a>
</div>
<div class="split">
    <section class="panel space-y-3">
        <h2>Синхронізація HUMAN</h2>
        @if($run)
            <span class="badge {{ $run->status === 'applied' ? 'ok' : 'wait' }}">{{ ['preview'=>'Попередній перегляд','review'=>'Потрібна звірка','applied'=>'Опрацьовано','superseded'=>'Замінено','rejected'=>'Відхилено'][$run->status] }}</span>
            <p>Знімок №{{ $run->id }} · {{ $local($run->received_at) }}</p>
        @else
            <p>Ще немає знімків за цей семестр.</p>
        @endif
        <p>{{ $term->published_at ? 'Розрахунок опубліковано' : 'Нарахування ще не опубліковано' }}</p>
        <a class="btn" href="{{ route('stars.learning') }}">Перейти до звірки →</a>
    </section>
    <section class="panel space-y-3">
        <h2>Найближче Колесо фортуни</h2>
        @if($wheel)
            <strong>{{ $wheel->name }}</strong>
            <span class="badge">{{ ['draft'=>'Чернетка','planned'=>'Заплановано','live'=>'Триває розіграш'][$wheel->status] }}</span>
            <p>Початок · {{ $wheel->wheel_starts_at ? $local($wheel->wheel_starts_at) : 'Час уточнюється' }}</p>
            @if($wheel->exchange)
                <p>Закриття обміну · {{ $local($wheel->exchange->closes_at) }}</p>
            @endif
        @else
            <p>Заходів поки немає.</p>
        @endif
        <a class="btn" href="{{ route('stars.wheel',['event'=>$wheel?->id]) }}">Керувати заходом →</a>
    </section>
</div>
<section class="panel space-y-3">
    <h2>Швидкі дії</h2>
    <div class="flex gap-2">
        <a class="btn btn-primary" href="{{ route('stars.students') }}">{{ $students->isEmpty() ? 'Імпортувати учнів' : 'Перевірити активацію' }}</a>
        @if($term->published_at)<a class="btn" href="{{ route('stars.ledger') }}#grant">Нарахувати зірки</a>@endif
        <a class="btn" href="{{ route('stars.products') }}">Додати фізичний товар</a>
        <a class="btn" href="{{ route('stars.games') }}">Запланувати гру</a>
    </div>
</section>
@endsection
