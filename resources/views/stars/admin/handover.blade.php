@php
    $claimCount = $handover->sum(fn ($group) => $group->count());
    $button = $live ? 'Завершити подію' : 'Підтвердити вручення';
@endphp
<form id="handover" class="panel space-y-3" method="post"
      action="{{ $live ? $command('finish') : route('stars.claim-many', $id) }}"
      data-confirm="{{ $button }} · {{ $event->name }}?">
    @include('stars.admin.key')
    <input type="hidden" name="preview" value="{{ $preview['preview'] }}">
    <h2>{{ $live ? 'Завершення події' : 'Масове вручення' }} · {{ $event->name }}</h2>
    @if($live)
        <p>До повернення {{ $preview['count'] }} кв. · {{ $preview['total'] }} ⭐</p>
    @endif
    @if($show)
        <p class="text-danger">Квиток {{ $describe($current) }} ще не оголошено. Натисни «Показано · далі» після оголошення, щоб включити його до вручення.</p>
    @endif
    @if($claimCount)
        <p>{{ $live ? 'Під час завершення події' : 'Після підтвердження' }} всі оголошені призи, крім виграшів виключених учнів, отримають статус «Вручено». Зірки й прикраси вже нараховано.</p>
        <details>
            <summary>Переглянути призи й виключити окремих учнів</summary>
            <p>Познач лише тих, кому ще не передали подарунки. Їхні призи залишаться зі статусом «Очікує вручення».</p>
            <div class="recipients grid sm:grid-cols-2 gap-2 mt-3">
                @foreach($claimNames as $studentId => $name)
                    @if($group = $handover->get($studentId))
                        <label class="recipient">
                            <input type="checkbox" name="exclude_students[]" value="{{ $studentId }}" data-count="{{ $group->count() }}">
                            <span data-name="{{ $name }}">{{ $name }} · {{ $names[$studentId] }}
                                @foreach($group as $spin)
                                    <small>№{{ $tickets[$spin->ticket_id]->ticket_no }} · {{ json_decode($spin->result_json, true)['label'] }}</small>
                                @endforeach
                            </span>
                        </label>
                    @endif
                @endforeach
            </div>
        </details>
        <div class="flex items-center gap-2" aria-live="polite">
            <span class="badge ok" id="claim-count">Призів до вручення · {{ $claimCount }} · Учнів · {{ $handover->count() }}</span>
            <span class="badge wait" id="claim-skipped" hidden></span>
        </div>
        <input type="hidden" name="notify" value="0">
        <label class="block"><input type="checkbox" id="claim-notify" name="notify" value="1" checked> Надіслати учням сповіщення про вручення</label>
        @if($live && $preview['count'])
            <p>Ця позначка не впливає на сповіщення про повернення зірок за невикористані квитки.</p>
        @endif
    @endif
    <label class="block"><input type="checkbox" name="confirmed" value="1" required>
        @if($live) Підтверджую завершення події та повернення за невикористані квитки@else Підтверджую вручення всім, крім виключених учнів@endif
    </label>
    <button class="btn {{ $live ? 'btn-danger' : 'btn-primary' }}" type="submit">{{ $button }}</button>
</form>
@if($claimCount)
    <script>
        (() => {
            const form = document.getElementById('handover');
            const title = form.dataset.confirm;
            const people = form.querySelectorAll('[data-count]');
            const skipped = document.getElementById('claim-skipped');
            const notify = document.getElementById('claim-notify');
            const confirmed = form.elements.confirmed;
            function update() {
                const excluded = [...people].filter(input => input.checked);
                const prizes = {{ $claimCount }} - excluded.reduce((sum, input) => sum + Number(input.dataset.count), 0);
                const count = 'Призів до вручення · ' + prizes + ' · Учнів · ' + (people.length - excluded.length);
                document.getElementById('claim-count').textContent = count;
                skipped.hidden = excluded.length === 0;
                skipped.textContent = skipped.hidden ? '' : 'Виключено учнів · ' + excluded.length;
                notify.disabled = !prizes;
                form.querySelector('button').disabled = @json($finished) && !prizes;
                const exceptions = excluded.length > 0 && excluded.length <= 4
                    ? ' Пропустити — ' + excluded.map(input => input.nextElementSibling.dataset.name).join(', ') + '.'
                    : excluded.length ? ' Виключено учнів · ' + excluded.length + '.' : '';
                form.dataset.confirm = title + ' ' + count + '.' + exceptions + ' ' +
                    (prizes && notify.checked ? 'Зі сповіщеннями про вручення.' : 'Без сповіщень про вручення.');
            }
            form.addEventListener('change', e => {
                if (e.target !== confirmed) confirmed.checked = false;
                update();
            });
            window.addEventListener('pageshow', update);
            update();
        })();
    </script>
@endif
