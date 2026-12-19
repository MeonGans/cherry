@extends('stars.admin.layout')
@section('content')
@if($students->isEmpty())
    <form id="roster" class="panel space-y-3" method="post" enctype="multipart/form-data" action="{{ route('stars.import') }}">
        @include('stars.admin.key')
        <h1 class="text-xl font-bold">Початковий список класу</h1>
        <details>
            <summary>Як підготувати файл</summary>
            <p>У файлі JSON до 2 МБ потрібні два масиви.</p>
            <p><b>courses</b> · для кожного курсу вкажіть код HUMAN <code>course_code</code> рядком, унікальний ключ предмета <code>subject_key</code>, назву <code>title</code> і стан <code>is_enabled</code> (true або false). Для «Здоров’я, безпека та добробут» оберіть false.</p>
            <p><b>students</b> · {{ config('stars.expected_students') }} учнів без СФН. Збережіть коди як текст із початковими нулями й регістром. В об’єкті курсів ключем є код курсу, значенням є номер підгрупи рядком або порожній рядок. Включіть вимкнені курси, які вивчає учень.</p>
            <p>Курси без першої тематичної оцінки можна записати окремо у <code>pending_courses</code> в тому самому форматі. Поки HUMAN їх не показує, звірка працює без них.</p>
        </details>
        <label>JSON з курсами, складом підгруп і підготовленими кодами
            <input class="form-input" type="file" name="file" required accept=".json">
        </label>
        <fieldset class="grid gap-2 md:grid-cols-3">
            <legend>Назви полів у кожному записі students</legend>
            @foreach(['full_name'=>'ПІБ у HUMAN','display_name'=>'Ім’я для бота','public_alias'=>'Псевдонім для проєктора','activation_code'=>'Код активації','courses'=>'Курси'] as $key => $label)
                <label>{{ $label }}<input class="form-input" name="columns[{{ $key }}]" required maxlength="100" value="{{ $key }}"></label>
            @endforeach
        </fieldset>
        <button class="btn btn-outline-primary" type="button" id="check-roster">Перевірити список</button>
        <p role="status" id="roster-status"></p>
        <ol id="roster-preview"></ol>
        <input type="hidden" name="proof">
        <button class="btn btn-primary" disabled type="submit">Підтвердити імпорт</button>
    </form>
    <script>
    (() => {
        const form = document.getElementById('roster');
        const status = document.getElementById('roster-status');
        const list = document.getElementById('roster-preview');
        const submit = form.querySelector('[type=submit]');
        let version = 0;
        function reset() {
            version++;
            form.elements.proof.value = '';
            submit.disabled = true;
            list.replaceChildren();
            status.textContent = '';
        }
        form.addEventListener('input', reset);
        document.getElementById('check-roster').onclick = async () => {
            reset();
            if (!form.reportValidity()) return;
            const check = version;
            const body = new FormData(form);
            body.set('preview', '1');
            status.textContent = 'Перевіряємо список…';
            try {
                const response = await fetch(form.action, {method:'POST', body, headers:{Accept:'application/json'}});
                const data = await response.json();
                if (check !== version) return;
                if (!response.ok) { status.textContent = data.message; return; }
                data.students.forEach((row, i) => {
                    const li = document.createElement('li');
                    li.textContent = '№' + (i+1) + ' · ' + row.join(' · ');
                    list.append(li);
                });
                status.textContent = 'Учнів та унікальних кодів по ' + data.students.length + '. Звірте ПІБ, ім’я, псевдонім і кількість курсів з оригіналом.';
                form.elements.proof.value = data.proof;
                submit.disabled = false;
            } catch {
                if (check === version) status.textContent = 'Не вдалося перевірити файл. Оновіть сторінку й повторіть спробу.';
            }
        };
    })();
    </script>
@else
    <div class="panel table-responsive">
    <div class="mb-5 flex justify-between items-center gap-2">
        <h2>Список класу · {{ count($students) }}</h2>
        <input type="search" class="form-input max-w-md" placeholder="Пошук учня" data-table-search="#students">
    </div>
    <table id="students"><thead><tr><th>Профіль учня</th><th>Курси HUMAN</th><th>Telegram</th><th>Баланс</th></tr></thead>
        <tbody>@foreach($students as $s)
            <tr><td><details><summary>{{ $s->full_name }}</summary>
                <p>№{{ $s->id }} · {{ $s->display_name }}</p>
                <p>На проєкторі · {{ $s->public_alias }}</p>
                <a href="{{ route('stars.ledger', ['student' => $s->id]) }}">Історія операцій →</a>
            </details></td>
                <td><details><summary>{{ count($roster[$s->id] ?? []) }} активних курсів @if(!empty($waiting[$s->id])) · очікують оцінки {{ count($waiting[$s->id]) }}@endif</summary>
                    @foreach($waiting[$s->id] ?? [] as $item)
                        <p>Очікує оцінки · {{ $item['title'] }} · {{ $item['course_code'] }} · підгрупа {{ $item['subgroup'] ?: '—' }}</p>
                        @if($item['choices'])
                            <form method="post" class="space-y-2" action="{{ route('stars.pending', [$s->id, $item['course_id']]) }}">
                                @include('stars.admin.key')
                                @method('PUT')
                                <input type="hidden" name="term_id" value="{{ $term->id }}">
                                <input type="hidden" name="sync_version" value="{{ $term->sync_version }}">
                                <select class="form-select" name="choice" aria-label="Інша підгрупа" required>
                                    <option value="">Виберіть іншу підгрупу</option>
                                    @foreach($item['choices'] as $key => $target)
                                        <option value="{{ $key }}">{{ $target['title'] }} · {{ $target['course_code'] }} · підгрупа {{ $target['subgroup'] ?: '—' }}</option>
                                    @endforeach
                                </select>
                                <label><input type="checkbox" name="confirmed" value="1" required> Звірено з HUMAN</label>
                                <button class="btn btn-outline-primary">Змінити підгрупу до першої оцінки</button>
                                <p>Після зміни повторіть звірку HUMAN.</p>
                            </form>
                        @endif
                    @endforeach
                    @foreach($roster[$s->id] ?? [] as $item)<p>{{ $item['title'] }} {{ $item['subgroup'] }}</p>@endforeach
                </details></td>
                <td><details><summary><span class="badge {{ $s->activated_at ? 'ok' : 'wait' }}">{{ $s->activated_at ? 'Активовано' : 'Очікує' }}</span></summary>
                    <form method="post" class="space-y-2" action="{{ route('stars.rebind', $s->id) }}">
                        @include('stars.admin.key')
                        <input class="form-input" type="password" autocomplete="new-password" required name="activation_code" placeholder="Новий код">
                        <label><input required type="checkbox" name="confirmed" value="1"> Від’єднати Telegram і завершити сесії</label>
                        <button class="btn btn-outline-danger">Замінити код</button>
                    </form>
                </details></td>
                <td class="{{ $s->balance < 0 ? 'text-danger' : '' }}">{{ $s->balance }} ⭐</td></tr>
        @endforeach</tbody></table>
    </div>
@endif

@endsection
