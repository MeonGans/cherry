@extends('layouts.app')
@section('page-title', 'Stars · '.$class->name)
@section('content')
<div class="space-y-5">
    <nav class="flex flex-wrap gap-2">
        @foreach(['admin'=>'Огляд','students'=>'Учні','learning'=>'Навчання','ledger'=>'Зірки','wheel'=>'Колесо','shop'=>'Магазин та ігри','settings'=>'Налаштування'] as $key => $label)
            <a class="btn {{ request()->routeIs('stars.'.$key) ? 'btn-primary' : 'btn-outline-primary' }}" href="{{ route('stars.'.$key) }}">{{ $label }}</a>
        @endforeach
    </nav>
    @if(session('success'))<div class="panel text-success">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="panel text-danger">{{ $errors->first() }}</div>@endif
    @if(request()->routeIs('stars.admin'))
        <section class="panel space-y-3">
            <h1 class="text-xl font-bold">{{ $class->name }} · {{ $term->term_no }} семестр HUMAN {{ $term->year_start }}/{{ $term->year_start+1 }}</h1>
            <p>Активні учні · {{ $students->count() }}. З Telegram · {{ $students->whereNotNull('activated_at')->count() }}.</p>
            @if($wheel)
                <a class="text-primary" href="{{ route('stars.wheel',['event'=>$wheel->id]) }}">{{ $wheel->name }} · куплено квитків {{ $wheel->sold }}</a>
                @if($wheel->exchange)
                    <p>Закриття обміну · {{ \Carbon\Carbon::parse($wheel->exchange->closes_at,'UTC')->tz(\App\Services\Stars\StarsClock::kyiv())->format('d.m.Y H:i') }} за Києвом
                        · {{ ['draft'=>'Чернетка','scheduled'=>'Заплановано','closed'=>'Закрито'][$wheel->exchange->status] }}</p>
                @endif
            @endif
            <p>{{ $term->published_at ? 'Розрахунок опубліковано' : 'Нарахування за семестр ще не опубліковано' }}</p>
            <a class="text-primary" href="{{ route('stars.ledger') }}">Рішення вчителя · {{ $pending->count() }}</a>
            <p>Кабінет учня {{ config('stars.students') ? 'відкритий' : 'закритий' }}. Відправлення {{ config('stars.outbound') ? 'увімкнено' : 'вимкнено' }}.</p>
        </section>
    @elseif(request()->routeIs('stars.students'))
        @if($students->isEmpty())
            <form id="roster" class="panel space-y-3" method="post" enctype="multipart/form-data" action="{{ route('stars.import') }}">
                @include('stars.admin.key')
                <h1 class="text-xl font-bold">Початковий список класу</h1>
                <details>
                    <summary>Як підготувати файл</summary>
                    <p>У файлі JSON до 2 МБ потрібні два масиви.</p>
                    <p><b>courses</b> · для кожного курсу вкажіть код HUMAN <code>course_code</code> рядком, унікальний ключ предмета <code>subject_key</code>, назву <code>title</code> і стан <code>is_enabled</code> (true або false). Для «Здоров’я, безпека та добробут» оберіть false.</p>
                    <p><b>students</b> · {{ config('stars.expected_students') }} учнів без СФН. Збережіть коди як текст із початковими нулями й регістром. В об’єкті курсів ключем є код курсу, значенням є номер підгрупи рядком або порожній рядок. Включіть вимкнені курси, які вивчає учень.</p>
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
                <table><thead><tr><th>ID · ПІБ</th><th>Курси HUMAN</th><th>Telegram</th><th>Баланс</th></tr></thead>
                <tbody>@foreach($students as $s)
                    <tr><td>{{ $s->id }} · {{ $s->full_name }} · {{ $s->public_alias }}</td>
                        <td><details><summary>{{ count($roster[$s->id] ?? []) }} курсів</summary>
                            @foreach($roster[$s->id] ?? [] as $item)<p>{{ $item['title'] }} {{ $item['subgroup'] }}</p>@endforeach
                        </details></td>
                        <td><details><summary>{{ $s->activated_at ? 'Активовано' : 'Очікує' }}</summary>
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
    @elseif(request()->routeIs('stars.learning'))
        <section class="panel space-y-3">
            <h1 class="text-xl font-bold">Звірка HUMAN</h1>
            <p>ID класу {{ $class->class_id }} · список {{ $class->roster_version }} · курси {{ $term->config_version }} · знімок {{ $term->sync_version }}</p>
            @if($recent->isNotEmpty())
                <details><summary>Останні звірки</summary>
                    @foreach($recent as $item)
                        <p><a class="text-primary" href="{{ route('stars.learning', ['run' => $item->id]) }}">№{{ $item->id }} · {{ \Carbon\Carbon::parse($item->received_at, 'UTC')->tz(\App\Services\Stars\StarsClock::kyiv())->format('d.m.Y H:i') }}</a></p>
                    @endforeach
                </details>
            @endif
            @include('stars.admin.token-controls')
            <form method="post" action="{{ route('stars.file') }}" enctype="multipart/form-data" class="flex flex-wrap gap-3">
                @csrf
                <input type="file" name="file" aria-label="Знімок HUMAN" accept=".json" required>
                <button class="btn btn-primary">Синхронізувати з JSON</button>
            </form>
            <p>Після першої публікації повний знімок автоматично зарахує додатну різницю.</p>
            <details><summary>Курси й усі їхні підгрупи</summary>
                @foreach($courses as $course)
                    <form class="flex items-center justify-between gap-2 py-2" method="post" action="{{ route('stars.toggle', $course->id) }}">
                        @include('stars.admin.key')
                        @method('PUT')
                        <input type="hidden" name="config_version" value="{{ $term->config_version }}">
                        <input type="hidden" name="is_enabled" value="{{ (int)!$course->is_enabled }}">
                        <span>{{ $course->title }} · {{ $course->course_code }}</span>
                        <button class="btn btn-sm btn-outline-primary">{{ $course->is_enabled ? 'Вимкнути' : 'Увімкнути' }}</button>
                    </form>
                @endforeach
            </details>
        </section>
        @if($run)
            <section class="panel space-y-3">
                <h2 class="text-lg font-bold">Знімок №{{ $run->id }} · {{ ['preview'=>'попередній перегляд','review'=>'потрібна звірка','applied'=>'опрацьовано','superseded'=>'замінено'][$run->status] }}</h2>
                <p>UUID <code>{{ $run->run_uuid }}</code> · список {{ $run->roster_version }} · курси {{ $run->config_version }} · версія знімка {{ $summary['sync_version'] }}</p>
                <p>{{ $summary['reason'] ?? '' }} Оцінок · {{ $summary['numeric'] }}. Розраховано · {{ $summary['total'] }} ⭐. На перевірці · {{ $summary['review_count'] }}.</p>
                @if(count($preview) && count($preview) === $students->count())
                    <p>База {{ $preview->sum('base_points') }} · прогрес {{ $preview->sum('progress_points') }} · серії {{ $preview->sum('streak_points') }}</p>
                @endif
                @foreach($preview as $row)
                    @php($detail = json_decode($row->breakdown_json, true))
                    <details>
                        <summary>{{ $students[$row->student_id]->full_name ?? 'Неактивний учень' }} · {{ $detail['numeric'] }} оц. · {{ $row->base_points }} + {{ $row->progress_points }} + {{ $row->streak_points }} = {{ $detail['total'] }} ⭐ ({{ sprintf('%+d', $row->diff) }})</summary>
                        @include('stars.admin.detail')
                    </details>
                @endforeach
                @if($run->status === 'preview')
                    <form method="post" action="{{ route('stars.publish', $run->id) }}">
                        @include('stars.admin.key')
                        <label><input type="checkbox" required> Звірено всіх учнів ({{ count($preview) }}/{{ $students->count() }}), курси та порядок оцінок</label>
                        <button class="btn btn-primary mt-3">Опублікувати {{ $summary['total'] }} ⭐</button>
                    </form>
                @endif
            </section>
        @endif
    @else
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
            <h2 class="text-lg font-bold">Ручна винагорода</h2>
            <label><input type="checkbox" id="all"> Весь клас</label>
            <div class="grid gap-2 sm:grid-cols-2">@foreach($students as $s)
                <label><input type="checkbox" name="students[]" value="{{ $s->id }}"> {{ $s->full_name }}</label>
            @endforeach</div>
            <label>На одного учня<input class="form-input" required type="number" min="1" max="1000000" name="amount"></label>
            <label>За що<input class="form-input" required maxlength="500" name="note"></label>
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
                grant.querySelector('button').disabled = !(sum > 0);
            }
            grant.addEventListener('input', recalculate);
            recalculate();
        </script>
        @else
            <p class="panel">Ручні винагороди відкриються після першої публікації HUMAN.</p>
        @endif
        <section class="panel space-y-3">
            <h2 class="text-lg font-bold">Історія</h2>
            @forelse($ledger as $entry)
                <details><summary>{{ \Carbon\Carbon::parse($entry->posted_at, 'UTC')->tz(\App\Services\Stars\StarsClock::kyiv())->format('d.m.Y H:i') }}
                    · {{ $students[$entry->student_id]->full_name ?? 'Неактивний учень' }}
                    · {{ $entry->note ?? 'HUMAN' }} · {{ sprintf('%+d', $entry->delta) }} ⭐</summary>
                    <p>{{ $entry->balance_after - $entry->delta }} → {{ $entry->balance_after }} ⭐</p>
                    @include('stars.admin.detail', ['detail' => json_decode($entry->detail_json, true)])
                </details>
            @empty<p>Проведень ще немає.</p>@endforelse
            {{ $ledger->links() }}
        </section>
    @endif
</div>
@endsection
