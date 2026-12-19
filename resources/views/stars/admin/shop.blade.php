@extends('stars.admin.layout')
@section('content')
@php
    $zone = App\Services\Stars\StarsClock::kyiv();
    $date = fn($s) => Carbon\CarbonImmutable::parse($s,'UTC')->tz($zone)->format('d.m.Y H:i');
@endphp
@include('stars.admin.catalog')
<div class="flex gap-2"><a class="btn" href="#prices">Каталог і ціни</a><a class="btn" href="#orders">Повернення</a><a class="btn" href="{{ route('stars.games') }}">Світлячки →</a></div>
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
    <details id="prices" class="panel space-y-2"><summary>Базові ціни у зірках · {{ count($items) }} товарів</summary>
        @foreach($items as $item)
            <form method="post" action="{{ route('stars.price',$item->id) }}" class="price flex flex-wrap gap-2 items-center">
                @include('stars.admin.key')
                <input type="hidden" name="version" value="{{ $item->price_version }}">
                @if($item->asset_path)<img src="/{{ $item->asset_path }}" width="48" alt="">@endif
                <span class="badge">{{ $collections[$item->collection_id] }} · {{ ['avatar'=>'Аватар','frame'=>'Рамка','background'=>'Фон'][$item->slot] }}</span>
                <label>{{ $item->name }} <input type="number" name="price" min="1" max="1000000" value="{{ $item->base_price }}" required aria-label="Ціна в зірках"></label>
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
<script>
for (const form of document.querySelectorAll('.refund')) {
    form.onchange = () => {
        const total = [...form.querySelectorAll(':checked')].reduce((s,x)=>s+Number(x.dataset.paid),0);
        form.elements.total.value = total;
        form.dataset.confirm = 'Повернути '+total+' ⭐ за вибрані речі?';
        const button = form.querySelector('button');
        button.disabled = !total;
        button.textContent = 'Повернути '+total+' ⭐';
    };
}
</script>
@endsection
