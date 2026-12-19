@extends('stars.admin.layout')
@section('content')
@php
    $zone = App\Services\Stars\StarsClock::kyiv();
    $mondayDate = App\Services\Stars\StarsClock::now()->tz($zone)->startOfWeek(1)->toDateString();
    $monday = App\Services\Stars\StarsClock::now()->tz($zone)->startOfWeek(1)->addWeek()->toDateString();
@endphp
    <section class="panel space-y-3" id="games">
        <h2 class="text-xl font-bold">Світлячки</h2>
        <p>Винагорода за перші 7 спалахів на п’ятому рівні зараховується один раз на тиждень. Ліміт діє з понеділка за Києвом.</p>
        @unless($weeks->contains('week_start', $mondayDate))
            <p class="badge">Поточний тиждень · 1 ⭐ за замовчуванням</p>
        @endunless
        @foreach($weeks as $week)
            <p>@if($week->week_start === $mondayDate)<span class="badge ok">Поточний тиждень</span>@endif {{ $week->week_start }} · {{ ['active'=>'З виплатою','practice'=>'Для рекорду','paused'=>'Пауза'][$week->game_mode] }}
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
<script>
const plan = document.getElementById('plan');
plan.onchange = () => {
    const active = plan.game_mode.value==='active';
    if (!active) plan.multiplier.value='1';
    plan.multiplier.closest('label').hidden=!active;
    plan.announce.disabled=plan.multiplier.value!=='2';
    if (plan.announce.disabled) plan.announce.checked=false;
    plan.dataset.confirm = 'Зберегти умови на 7 днів з '+plan.week_start.value+'? Ліміт за тиждень — '+(plan.game_mode.value==='active'?plan.multiplier.value:0)+' ⭐.';
};
plan.onchange();
</script>
@endsection
