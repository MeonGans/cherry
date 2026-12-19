@extends('layouts.app')
@section('page-title','Stars · Магазин та ігри')
@section('content')
@php
    $zone = App\Services\Stars\StarsClock::kyiv();
    $date = fn($s) => Carbon\CarbonImmutable::parse($s,'UTC')->tz($zone)->format('d.m.Y H:i');
    $monday = App\Services\Stars\StarsClock::now()->tz($zone)->startOfWeek(1)->addWeek()->toDateString();
@endphp
<div class="space-y-5">
    <nav class="flex flex-wrap gap-2"><a href="{{ route('stars.admin') }}" class="btn btn-outline-primary">← Огляд Stars</a>
        <a class="btn btn-outline-primary" href="#orders">Повернення</a><a class="btn btn-outline-primary" href="#games">Світлячки</a></nav>
    @if(session('success'))<div class="panel text-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="panel text-danger">{{ $errors->first() }}</div>@endif
    <section class="panel space-y-3">
        <h2 class="text-xl font-bold">Знижки · {{ $class->name }}</h2>
        <p>Час за Києвом. Кінець періоду не входить до акції. Заплануйте до початку тижня, інакше система вибере випадкову пропозицію.</p>
        @foreach($discounts as $d)
            <p>{{ $date($d->starts_at) }} — {{ $date($d->ends_at) }} · {{ $items->get($d->item_id)?->name ?? 'Пропущено' }}
                @if($d->item_id) −{{ $d->percent_off }}% · {{ $d->mode==='random'?'випадкова':'вручну' }} @endif</p>
        @endforeach
        <form method="post" action="{{ route('stars.discount') }}" class="flex flex-wrap gap-2 items-end">
            @include('stars.admin.key')
            <label>Товар<select class="form-select" name="item_id">@foreach($items as $item)
                @if($item->is_active && $item->base_price>1)<option value="{{ $item->id }}">{{ $item->name }} · {{ $item->base_price }} ⭐</option>@endif
            @endforeach</select></label>
            <label>Знижка<select name="percent" class="form-select">@foreach([10,20,30] as $p)<option value="{{ $p }}">{{ $p }}%</option>@endforeach</select></label>
            <label>Від<input class="form-input" name="start" type="datetime-local" required></label>
            <label>До<input class="form-input" name="end" type="datetime-local" required></label>
            <button class="btn btn-primary">Призначити знижку</button>
        </form>
    </section>
    <details class="panel space-y-2"><summary>Базові ціни · {{ count($items) }} товарів</summary>
        @foreach($items as $item)
            <form method="post" action="{{ route('stars.price',$item->id) }}" class="flex flex-wrap gap-2 items-center">
                @include('stars.admin.key')
                <input type="hidden" name="version" value="{{ $item->price_version }}">
                <img src="/{{ $item->asset_path }}" width="48" alt="">
                <label>{{ $item->name }} <input type="number" name="price" min="1" max="1000000" value="{{ $item->base_price }}" required> ⭐</label>
                <button class="btn btn-outline-primary">Зберегти ціну</button>
            </form>
        @endforeach
    </details>
    <section class="panel space-y-3" id="orders">
        <h2 class="text-xl font-bold">Покупки та повернення</h2>
        @forelse($orders as $order=>$lines)
            <form method="post" action="{{ route('stars.refund',$order) }}" class="space-y-2 refund">
                @include('stars.admin.key')
                <strong>№{{ $order }} · {{ $students[$lines->first()->student_id] }} · {{ $date($lines->first()->created_at) }}</strong>
                @foreach($lines as $l)
                    <label class="block"><input type="checkbox" name="lines[]" value="{{ $l->id }}" data-paid="{{ $l->paid_price }}" @disabled($l->refund_id)>
                        {{ $items[$l->item_id]->name }} · {{ $l->base_price }} ⭐ −{{ $l->percent_off }}% · сплачено {{ $l->paid_price }} ⭐
                        @if($l->refund_id) · повернено №{{ $l->refund_id }} @endif
                    </label>
                @endforeach
                @if($lines->whereNull('refund_id')->count())
                    <input type="hidden" name="total"><input type="hidden" name="confirmed" value="1">
                    <button class="btn btn-outline-primary" disabled>Повернути 0 ⭐</button>
                @endif
            </form>
        @empty <p>Покупок ще немає.</p> @endforelse
    </section>
    <section class="panel space-y-3" id="games">
        <h2 class="text-xl font-bold">Світлячки</h2>
        @foreach($weeks as $week)
            <p>{{ $week->week_start }} · {{ ['active'=>'З виплатою','practice'=>'Для рекорду','paused'=>'Пауза'][$week->game_mode] }}
                {{ $week->game_mode==='active'?$week->multiplier.' ⭐':'' }} {{ $week->announce?'· з анонсом':'' }}</p>
        @endforeach
        <form method="post" action="{{ route('stars.week') }}" class="flex flex-wrap gap-2 items-end" id="plan">
            @include('stars.admin.key')
            <label>Понеділок<input type="date" name="week_start" min="{{ $monday }}" step="7" value="{{ $monday }}" class="form-input" required></label>
            <label>Режим<select class="form-select" name="game_mode"><option value="active">З виплатою</option><option value="practice">Для рекорду</option><option value="paused">Пауза</option></select></label>
            <label>За 7 спалахів<select class="form-select" name="multiplier"><option value="1">1 ⭐</option><option value="2">Комбо ×2 · 2 ⭐</option></select></label>
            <label><input type="checkbox" name="announce" value="1"> Повідомити про комбо о 10:00</label>
            <button class="btn btn-primary">Зберегти тиждень</button>
        </form>
    </section>
</div>
<script>
for (const form of document.querySelectorAll('.refund')) {
    form.onchange = () => {
        const total = [...form.querySelectorAll(':checked')].reduce((s,x)=>s+Number(x.dataset.paid),0);
        form.elements.total.value = total;
        const button = form.querySelector('button');
        button.disabled = !total;
        button.textContent = 'Повернути '+total+' ⭐';
    };
    form.onsubmit = () => confirm('Повернути '+form.elements.total.value+' ⭐ за вибрані речі?');
}
const plan = document.getElementById('plan');
plan.onchange = () => {
    const active = plan.game_mode.value==='active';
    if (!active) plan.multiplier.value='1';
    plan.multiplier.hidden=!active;
    plan.announce.disabled=plan.multiplier.value!=='2';
    if (plan.announce.disabled) plan.announce.checked=false;
};
plan.onchange();
plan.onsubmit = () => confirm('Зберегти умови на 7 днів з '+plan.week_start.value+'? Ліміт за тиждень — '+(plan.game_mode.value==='active'?plan.multiplier.value:0)+' ⭐.');
</script>
@endsection
