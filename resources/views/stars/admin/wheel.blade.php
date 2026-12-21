@extends('stars.admin.layout')
@section('content')
@php
    $local = fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value, 'UTC')->setTimezone(\App\Services\Stars\StarsClock::kyiv())->format('Y-m-d\TH:i') : '';
    $section = $settings ? 'settings' : 'wheel';
@endphp
<div class="space-y-5">
    @unless($settings)
        <div class="flex flex-wrap gap-2">
            @if(config('stars.lab'))<a class="btn btn-outline-primary" href="{{ route('stars.lab') }}#snapshots">Збереження класу</a>@endif
            @if($event)<a class="btn btn-outline-primary" href="{{ route('stars.rehearsal',$event->id) }}">Репетиція колеса</a>@endif
            <a class="btn btn-primary" href="{{ route('stars.products',['event'=>$event?->id]) }}">Фізичні товари</a>
            @if($event)<a class="btn" href="#prizes">Призовий фонд</a><a class="btn" href="#tickets">Квитки та виграші</a>@endif
            @if($event?->status === 'live' || ($event?->status === 'finished' && $handover->isNotEmpty()))
                <a class="btn" href="#handover">{{ $event->status === 'live' ? 'Завершення події' : 'Масове вручення' }}</a>
            @endif
        </div>
    @endunless
    @if($settings)
        <a class="btn btn-primary" href="{{ route('stars.appearance') }}">Оформлення класу</a>
        <section class="panel space-y-2">
            <h2>Доступ і сповіщення</h2>
            <p>Кабінет учня {{ config('stars.students') ? 'відкритий' : 'закритий' }}. Відправлення {{ config('stars.outbound') ? 'увімкнено' : 'вимкнено' }}.</p>
        </section>
        <section class="panel space-y-3">
            <h2 class="text-lg font-semibold">Токен розширення HUMAN</h2>
            @include('stars.admin.token-controls')
        </section>
    @endif
    <section class="panel space-y-3">
        <h1 class="text-xl font-bold">{{ $class->name }} · {{ $settings ? 'Налаштування' : 'Колесо фортуни' }}</h1>
        <form class="flex gap-3" method="get">
            <select name="event" class="form-select" aria-label="Захід">
                @foreach($events as $row)
                    <option value="{{ $row->id }}" @selected($event?->id === $row->id)>{{ $row->name }} · семестр №{{ $row->semester_id }}</option>
                @endforeach
            </select>
            <button class="btn btn-outline-primary">Відкрити</button>
        </form>
        @unless($events->contains('semester_id', $period->id))
            <form method="post" action="{{ route('stars.event') }}" class="flex flex-wrap gap-3">
                @include('stars.admin.key')
                <input type="hidden" name="semester_id" value="{{ $period->id }}">
                <input type="hidden" name="from" value="{{ $section }}">
                <label>{{ $period->name }}<input class="form-input" name="name" required maxlength="120" placeholder="Назва заходу"></label>
                <button class="btn btn-primary">Створити захід</button>
            </form>
        @endunless
    </section>
    @if($event)
        <details class="panel" @if($settings || $editable) open @endif>
            <summary class="text-lg font-semibold">{{ $event->name }} · Обмін зірками · {{ ['draft'=>'Чернетка','scheduled'=>'Заплановано','closed'=>'Закрито'][$window?->status ?? 'draft'] }}</summary>
            <form method="post" action="{{ route('stars.exchange',$event->id) }}" class="space-y-3">
                @include('stars.admin.key')
                @method('PUT')
                <input type="hidden" name="from" value="{{ $section }}">
                <input type="hidden" name="version" value="{{ $window?->version ?? 0 }}">
                <fieldset class="grid gap-3 sm:grid-cols-2" @disabled(!$editable)>
                    <label>Назва заходу<input class="form-input" required maxlength="120" name="name" value="{{ $event->name }}"></label>
                    <label>Початок Колеса · Київ<input class="form-input" type="datetime-local" name="wheel_starts_at" value="{{ $local($event->wheel_starts_at) }}"></label>
                    <label>Обмін з · Київ<input class="form-input" required type="datetime-local" name="opens_at" value="{{ $local($window?->opens_at) }}"></label>
                    <label>Закриття · Київ<input class="form-input" required type="datetime-local" name="closes_at" value="{{ $local($window?->closes_at) }}"></label>
                    <label>Ціна квитка ⭐<input class="form-input" type="number" required min="1" name="ticket_price" value="{{ $window?->ticket_price }}"></label>
                    <div>Нагадування за Києвом <output id="remind">{{ str_replace('T',' ',$local($window?->remind_at)) }}</output></div>
                    @if($editable)
                        <button class="btn btn-outline-primary" name="status" value="draft">Зберегти чернетку</button>
                        <button class="btn btn-primary" name="status" value="scheduled">Запланувати обмін</button>
                    @endif
                </fieldset>
                <p>Після відкриття час і ціну зафіксовано. Колесо запускається вручну після закриття обміну. За бажанням можна вказати пізніший час, до якого запуск буде заблоковано.</p>
                <p class="text-danger" id="early-reminder" @if(!$window || $window->remind_at >= $window->opens_at) hidden @endif>Нагадування раніше відкриття. Його буде пропущено.</p>
            </form>
            @if($editable)
                <script>
                    (() => {
                        const output = document.getElementById('remind');
                        const form = output.form;
                        const warning = document.getElementById('early-reminder');
                        async function preview() {
                            const close = form.elements.closes_at.value;
                            warning.hidden = true;
                            output.value = '';
                            if (!close) return;
                            try {
                                const response = await fetch('{{ route('stars.reminder') }}?closes_at='+encodeURIComponent(close), {headers:{Accept:'application/json'}});
                                const {local} = await response.json();
                                if (form.elements.closes_at.value !== close) return;
                                output.value = local.replace('T',' ');
                                warning.hidden = !(local < form.elements.opens_at.value);
                            } catch { output.value = 'Перевірте час у збереженій чернетці.'; }
                        }
                        form.elements.opens_at.onchange = form.elements.closes_at.onchange = preview;
                    })();
                </script>
            @endif
        </details>
        @if(!$settings)
            @include('stars.admin.draw')
        @endif
    @endif
</div>

@endsection
