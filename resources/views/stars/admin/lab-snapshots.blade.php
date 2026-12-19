<section class="panel space-y-3" id="snapshots">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h2>Збереження тестового класу</h2>
        <a class="btn btn-outline-primary" href="{{ route('stars.wheel') }}">До колеса ↗</a>
    </div>
    @if($saves === null)
        <p>Щоб увімкнути збереження, виконай міграцію тестової бази через <code>php stars-test.php migrate --force</code>.</p>
    @else
        <p>Для повторного розіграшу закрий обмін і збережи клас до запуску колеса. Черга квитків залишиться тією самою. Призи для невикористаних квитків випадатимуть заново.</p>
        <form class="flex flex-wrap gap-2" method="post" action="{{ route('stars.lab.snapshot') }}">
            @csrf
            <input type="hidden" name="operation" value="save">
            <input class="form-input" style="flex:1 1 15rem" aria-label="Назва збереження" name="name" required maxlength="100" placeholder="Наприклад, перед стартом колеса">
            <button class="btn btn-primary">Зберегти стан</button>
        </form>
        @if($saves->isNotEmpty())
            <p>Відновлення поверне весь клас і час стенда до вибраного моменту. Активація Telegram збережеться. Старі повідомлення повторно не надійдуть. Доступне одне автозбереження перед останнім відновленням.</p>
        @endif
        @foreach($saves as $save)
            @php
                $kyiv = \App\Services\Stars\StarsClock::kyiv();
                $saved = \Carbon\CarbonImmutable::parse($save->created_at, 'UTC')->setTimezone($kyiv)->format('d.m.Y H:i:s');
                $clock = \Carbon\CarbonImmutable::parse($save->lab_time, 'UTC')->setTimezone($kyiv)->format('d.m.Y H:i:s');
            @endphp
            <article style="border-top:1px solid #ddd;padding-top:1rem;overflow-wrap:anywhere" class="space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <strong>@if($save->automatic)<span class="badge">Авто</span> @endif{{ $save->name }}</strong>
                    <small>Збережено {{ $saved }}</small>
                </div>
                <p>Час стенда {{ $clock }} · Київ</p>
                @if($save->event)
                    <p>{{ $save->event }} · Квитків {{ $save->tickets }} · Залишок призів {{ $save->prizes }} · Обертань {{ $save->spins }}</p>
                @endif
                <div class="flex flex-wrap gap-2">
                    @foreach(['restore' => $save->automatic ? 'Повернути попередній стан' : 'Відновити', 'delete' => 'Видалити'] as $operation => $button)
                        <form method="post" action="{{ route('stars.lab.snapshot') }}"
                              data-confirm="{{ $operation === 'restore' ? 'Відновити весь тестовий клас зі збереження «'.$save->name.'» від '.$saved.'? Поточний стан замінить попереднє автозбереження.' : 'Видалити збереження «'.$save->name.'» від '.$saved.' без можливості повернення?' }}">
                            @csrf
                            <input type="hidden" name="operation" value="{{ $operation }}">
                            <input type="hidden" name="snapshot_id" value="{{ $save->id }}">
                            <input type="hidden" name="confirmed" value="1">
                            <button class="btn {{ $operation === 'restore' ? 'btn-outline-primary' : 'text-danger' }}">{{ $button }}</button>
                        </form>
                    @endforeach
                </div>
            </article>
        @endforeach
    @endif
</section>
