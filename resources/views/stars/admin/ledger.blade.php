@extends('stars.admin.layout')
@section('content')
<form class="panel flex gap-3 items-center" action="{{ route('stars.ledger') }}#history">
    <label>Баланс та історія
        <select class="form-select" name="student">
            <option value="">Увесь клас · {{ $students->sum('balance') }} ⭐</option>
            @foreach($students as $s)
                <option value="{{ $s->id }}" @selected($student === $s->id)>{{ $s->full_name }} · {{ $s->balance }} ⭐</option>
            @endforeach
        </select>
    </label>
    <button class="btn">Показати історію</button>
</form>
@foreach($pending as $row)
    @php($detail = json_decode($row->breakdown_json, true))
    <section class="panel space-y-2">
        <h2 class="font-bold">{{ $students[$row->student_id]->full_name ?? 'Неактивний учень' }} · {{ $row->status === 'deferred' ? 'Відкладено' : 'Перерахунок HUMAN' }} · {{ $detail['total'] - $row->diff }} → {{ $detail['total'] }} ⭐</h2>
        @include('stars.admin.detail')
        <form method="post" class="flex gap-3" action="{{ route('stars.decision', $row->id) }}">
            @include('stars.admin.key')
            <button class="btn btn-primary" name="decision" value="confirm">Підтвердити {{ sprintf('%+d', $row->diff) }} ⭐</button>
            @if($row->status !== 'deferred')<button class="btn btn-outline-primary" name="decision" value="defer">Відкласти</button>@endif
        </form>
    </section>
@endforeach
@if($term->published_at)
<form class="panel space-y-3" method="post" action="{{ route('stars.grant') }}" id="grant">
    @include('stars.admin.key')
    <h2 class="text-lg font-bold">Нарахування та списання</h2>
    <label><input type="checkbox" id="all"> Весь клас</label>
    <div class="grid gap-2 sm:grid-cols-2">@foreach($students as $s)
        <label><input type="checkbox" name="students[]" value="{{ $s->id }}"> {{ $s->full_name }}</label>
    @endforeach</div>
    <label>На одного учня<input class="form-input" required type="number" min="-1000000" max="1000000" name="amount"></label>
    <p>Введіть 5 для нарахування або −5 для списання. Баланс може стати від’ємним. Списання зменшує ліміт на квитки й зберігає здобуті досягнення.</p>
    <label>Причина<input class="form-input" required maxlength="500" name="note"></label>
    <output id="total"></output>
    <button class="btn btn-primary" name="confirmed" value="1">Підтвердити нарахування</button>
</form>
<script>
    const grant = document.getElementById('grant');
    const group = grant.querySelectorAll('[name="students[]"]');
    function recalculate(event) {
        if (event?.target.id === 'all') group.forEach(box => box.checked = event.target.checked);
        const count = Array.from(group).filter(box => box.checked).length;
        const sum = count * Number(grant.elements.amount.value);
        document.getElementById('total').textContent = 'Учнів · ' + count + '. Разом · ' + sum + ' ⭐';
        const button = grant.querySelector('button');
        button.disabled = !sum || !grant.elements.amount.validity.valid;
        button.textContent = sum < 0 ? 'Підтвердити списання' : 'Підтвердити нарахування';
    }
    grant.addEventListener('input', recalculate);
    recalculate();
</script>
@else
    <p class="panel">Ручні операції відкриються після першої публікації HUMAN.</p>
@endif
<section id="history" class="panel space-y-3">
    <h2>Історія · {{ $students[$student]->full_name ?? 'Увесь клас' }}</h2>
    @forelse($ledger as $entry)
        <details><summary>{{ \Carbon\Carbon::parse($entry->posted_at, 'UTC')->tz(\App\Services\Stars\StarsClock::kyiv())->format('d.m.Y H:i') }}
            · {{ $students[$entry->student_id]->full_name ?? 'Неактивний учень' }}
            · {{ $entry->note ?? 'HUMAN' }} · {{ sprintf('%+d', $entry->delta) }} ⭐</summary>
            <p>{{ $entry->balance_after - $entry->delta }} → {{ $entry->balance_after }} ⭐</p>
            @isset($statuses[$entry->id])
                <p>Сповіщення · {{ $statuses[$entry->id] }}</p>
            @endisset
            @include('stars.admin.detail', ['detail' => json_decode($entry->detail_json, true)])
        </details>
    @empty<p>Проведень ще немає.</p>@endforelse
    <div class="flex justify-between">
            @if($ledger->previousPageUrl())<a href="{{ $ledger->previousPageUrl() }}">← Новіші</a>@endif
            <span>{{ $ledger->currentPage() }} / {{ $ledger->lastPage() }}</span>
            @if($ledger->nextPageUrl())<a href="{{ $ledger->nextPageUrl() }}">Старіші →</a>@endif
        </div>
</section>

@endsection
