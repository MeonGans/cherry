@extends('stars.admin.layout')
@section('content')
<section class="panel space-y-3" style="border-top:4px solid var(--accent)">
    <h2>Stars Test · {{ $now->format('d.m.Y H:i:s') }} за Києвом</h2>
    <p>&#64;{{ config('stars.username') }} · Доставка {{ config('stars.outbound') ? 'увімкнена' : 'вимкнена' }} · {{ $period->name }}</p>
    @if(!$student)
        <form method="post" action="{{ route('stars.lab.run') }}">
            @include('stars.admin.key')
            <button class="btn btn-primary" name="scenario" value="seed">Створити 30 тестових учнів</button>
        </form>
    @else
        <p><strong>{{ $student->full_name }} · {{ $student->balance }} ⭐</strong> · {{ $student->activated_at ? 'Telegram підключено' : 'Очікує активації' }}</p>
        @if(session('activation'))
            <p>Скопіюй одноразовий код і надішли його тестовому боту після /start. Після оновлення сторінки код зникне.</p>
            <code style="user-select:all">{{ session('activation') }}</code>
        @elseif(!$student->activated_at)
            <a href="{{ route('stars.students') }}">Задати новий код для Стіва в розділі «Учні»</a>
        @endif
    @endif
</section>
@if($student)
    @include('stars.admin.lab-snapshots')
    <section class="panel space-y-3" id="notifications">
        <div class="flex items-center justify-between gap-2">
            <h2>Баланс і сповіщення</h2>
            <a class="btn" href="{{ route('stars.lab.messages') }}">Приклади без зміни балансу ↗</a>
        </div>
        <div class="test-delivery space-y-2">
            <form class="flex items-center justify-between gap-2" method="post" action="{{ route('stars.lab.run') }}">
                @csrf
                @if($deliveryUntil)
                    <strong>Доставка дозволена до {{ $deliveryUntil->format('H:i:s') }} за реальним часом Києва</strong>
                    <button class="btn" name="scenario" value="delivery_off">Повернути тихі години</button>
                @else
                    <strong>Тихі години · 22:00–10:00 за Києвом</strong>
                    <button class="btn btn-primary" name="scenario" value="delivery_on" @disabled(!config('stars.outbound') || !$student->activated_at)>Дозволити на 15 хв</button>
                @endif
            </form>
            <p>Дозвіл діє лише для тестового бота. Спочатку увімкни його, потім створи подію. Час класу й заплановані ранкові підсумки не зміняться.</p>
            @if(!config('stars.outbound') || !$student->activated_at)
                <p>Для перевірки увімкни доставку на сервері й активуй тестового учня.</p>
            @elseif(!$student->notify_awards || !$student->notify_tickets)
                <p>Частину сповіщень вимкнено в кабінеті учня. Дозвіл не змінює цих налаштувань.</p>
            @endif
        </div>
        <form class="flex flex-wrap gap-2" method="post" action="{{ route('stars.lab.run') }}">
            @include('stars.admin.key')
            @foreach(['plus'=>'Додати 10 ⭐','grade'=>'Навчання +15 ⭐','adjust'=>'Коригування −5 ⭐','award'=>'Сповіщення про нагороду','collector'=>'Купити всі доступні прикраси'] as $key=>$label)
                <button class="btn btn-outline-primary" name="scenario" value="{{ $key }}">{{ $label }}</button>
            @endforeach
        </form>
        <p>Для колекції автоматично додається потрібна сума. Встановлення балансу створює окрему операцію.</p>
        <form class="flex flex-wrap gap-2" method="post" action="{{ route('stars.lab.run') }}">
            @include('stars.admin.key')
            <input aria-label="Новий баланс" class="form-input" type="number" name="balance" min="-10000" max="100000" value="1000" required>
            <button class="btn" name="scenario" value="balance">Встановити баланс</button>
        </form>
    </section>
    <section class="panel space-y-3" id="wheel">
        <h2>Колесо · {{ $period->open ? 'обмін відкрито' : 'обмін закрито' }}</h2>
        <p>Квитки коштують 30 ⭐. Для тестових покупок додається сума, якої бракує. Закриття починає новий тестовий семестр.</p>
        <form class="flex flex-wrap gap-2" method="post" action="{{ route('stars.lab.run') }}">
            @include('stars.admin.key')
            @foreach($period->open ? ['remind'=>'Нагадати про квитки','tickets'=>'3 квитки Стіву','crowd'=>'По квитку кожному','close'=>'Закрити обмін'] : ['exchange'=>'Відкрити обмін на добу'] as $key=>$label)
                <button class="btn btn-outline-primary" name="scenario" value="{{ $key }}">{{ $label }}</button>
            @endforeach
            <a class="btn" href="{{ route('stars.wheel') }}">Перейти до розіграшу</a>
        </form>
        <p>Нагадування діє один раз за розіграш, якщо вистачає зірок на квиток і сповіщення увімкнено. У тихі години спочатку <a href="#notifications">дозволь тестову доставку</a>.</p>
    </section>
    <section class="panel space-y-3" id="fireflies">
        <h2>Світлячки</h2>
        <form class="space-y-3" method="post" action="{{ route('stars.lab.run') }}">
            @include('stars.admin.key')
            <div class="grid gap-3 sm:grid-cols-2">
                <label>Режим<select class="form-select" name="mode"><option value="active">Звичайний</option><option value="combo">Комбо ×2</option><option value="practice">Тренування</option><option value="paused">Призупинено</option></select></label>
                <label>Рівень<input class="form-input" type="number" name="level" min="1" max="50" value="{{ $game?->level_no ?? 5 }}" required></label>
                <label>Спалахи (рівень + 2 цифри від 1 до 9, порожньо для випадкових)<input class="form-input" name="sequence" pattern="[1-9]{3,52}" placeholder="1234567" value="{{ $game ? implode('',json_decode($game->sequence_json)) : '' }}"></label>
                <label>Рекорд (0 або 3–100, порожньо без змін)<input class="form-input" type="number" name="record" min="0" max="100"></label>
            </div>
            <label><input type="checkbox" name="reset_reward" value="1"> Дозволити ще одну нагороду цього тижня. Зароблені зірки залишаться.</label>
            <button class="btn btn-primary" name="scenario" value="game">Замінити поточну спробу</button>
        </form>
        <p>Перевідкрий мініапку й натисни «Грати». Щоб повторити спалахи, збережи їх до початку гри.</p>
    </section>
    <section class="panel space-y-3" id="clock">
        <h2>Час стенда</h2>
        <p>Годинник іде далі від зазначеного моменту. Повернення часу не скасовує закриття обміну, видачі призів чи відправлення повідомлень.</p>
        <form class="flex flex-wrap gap-2" method="post" action="{{ route('stars.lab.run') }}">
            @include('stars.admin.key')
            <input class="form-input" type="datetime-local" aria-label="Час за Києвом" name="local" value="{{ $now->format('Y-m-d\TH:i') }}" required>
            <button class="btn" name="scenario" value="time">Змінити час</button>
        </form>
        <form method="post" action="{{ route('stars.lab.run') }}">@include('stars.admin.key')
            <button class="btn" name="scenario" value="real">Повернути реальний час</button>
        </form>
    </section>
    <section class="panel space-y-3" id="events">
        <h2>Останні 40 подій · час UTC</h2>
        @forelse($notices as $notice)
            <p>{{ $notice->visible_at }} · №{{ $notice->student_id }} · {{ $notice->kind }} · {{ $notice->suppressed_at ? 'пропущено' : ($notice->status ?? 'без доставки') }} {{ $notice->error_code }}</p>
        @empty
            <p>Подій ще немає.</p>
        @endforelse
    </section>
@endif
@endsection
