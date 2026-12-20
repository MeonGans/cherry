@php
    $id = $event->id;
    $live = $event->status === 'live';
    $finished = $event->status === 'finished';
    $show = $spins->firstWhere('shown_at', null);
    $current = $show ? $tickets[$show->ticket_id] : $tickets->firstWhere('status','current');
    $next = $tickets->firstWhere('status','next');
    $describe = fn ($t) => $t ? '№'.$t->ticket_no.' · '.$names[$t->student_id] : '—';
    $units = $stock->all();
    foreach ([30,50,100] as $amount) $units['stars/'.$amount] ??= (object)['kind'=>'stars','stars_amount'=>$amount,'label'=>$amount.' ⭐'];
    $units['chest'] ??= (object)['kind'=>'chest','label'=>'Скриня з прикрасою'];
    $command = fn ($name) => route('stars.command',[$id,$name]);
@endphp
<section class="panel space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-lg font-semibold">{{ ['draft'=>'Чернетка','planned'=>'Заплановано','live'=>'Розіграш','finished'=>'Завершено'][$event->status] }}</h2>
        <a class="btn btn-outline-primary" target="_blank" rel="noopener" href="{{ route('stars.screen',$id) }}">На проєктор ↗</a>
    </div>
    <p class="text-lg">Зараз {{ $describe($current) }} · Далі {{ $describe($next) }}</p>
    @if(!$live && !$finished && config('stars.lab'))
        <p>Перевірити одне обертання без списань можна в <a href="{{ route('stars.rehearsal', $id) }}">репетиції колеса</a>.
            Щоб перевірити всю чергу, спочатку <a href="{{ route('stars.lab') }}#snapshots">збережи клас</a>,
            потім у розділі <a href="{{ route('stars.lab') }}#clock">«Час стенда»</a> вибери час після закриття обміну та початку Колеса.</p>
    @endif
    <div class="flex flex-wrap gap-3">
        @if($event->status === 'planned' && $window?->status === 'closed')
            <form method="post" action="{{ $command('start') }}">
                @include('stars.admin.key')
                <button class="btn btn-primary">Почати розіграш</button>
            </form>
        @elseif($show)
            <form method="post" action="{{ $command('shown') }}">
                @include('stars.admin.key')
                <input type="hidden" name="ticket_id" value="{{ $current->id }}">
                <p>Після оголошення на проєкторі підтвердьте показ. Вручення фіксується в таблиці квитків.</p>
                <button class="btn btn-primary">Показано · далі</button>
            </form>
        @elseif($live && $current)
            @foreach(['spin'=>'Крутити','skip'=>'Пропустити'] as $key=>$title)
                <form method="post" action="{{ $command($key) }}">
                    @include('stars.admin.key')
                    <input type="hidden" name="ticket_id" value="{{ $current->id }}">
                    <button class="btn {{ $key === 'spin' ? 'btn-primary' : 'btn-outline-primary' }}">{{ $title }}</button>
                </form>
            @endforeach
        @endif
    </div>
</section>
<section class="panel space-y-3">
    <h2 id="prizes" class="text-lg font-semibold">Призи · доступно квитків {{ $capacity['tickets'] }} · пропущено {{ $tickets->where('status','skipped')->count() }}</h2>
    @unless($finished)
        <p>Доступно виграшів з урахуванням комплектів учнів · {{ $capacity['prizes'] }}</p>
        @if($capacity['tickets'] > $capacity['prizes'])
            <strong role="alert" class="text-danger">Бракує призів · {{ $capacity['tickets'] - $capacity['prizes'] }}</strong>
        @endif
    @endunless
    <p>Для фізичного призу виберіть товар із <a href="{{ route('stars.products', ['event'=>$id]) }}">каталогу Stars</a>. Після завершення заходу невикористані одиниці знову доступні.</p>
    @unless($finished)
        <form class="flex flex-wrap items-end gap-3" method="post" action="{{ route('stars.prizes',$id) }}">
            @include('stars.admin.key')
            @method('PUT')
            <input type="hidden" name="kind" value="physical">
            <label>Товар<select required class="form-select" name="product_id">
                <option value="">Оберіть товар</option>
                @foreach($products as $product)
                    @unless(isset($units['physical/'.$product->id]))
                        <option value="{{ $product->id }}">{{ $product->name }} · доступно {{ $product->quantity - $product->reserved }}</option>
                    @endunless
                @endforeach
            </select></label>
            <label>Кількість<input class="form-input w-20" type="number" name="quantity" min="1" required></label>
            @if($live)<input class="form-input" name="reason" placeholder="Причина" required>@endif
            <button class="btn btn-outline-primary">Додати товар</button>
        </form>
    @endunless
    <x-product-table>
            @foreach($units as $key=>$p)
                <tr data-empty-row>
                    <td>
                        @if(!empty($p->image))<img class="h-12 w-12 rounded object-contain" src="{{ $p->thumbnail ?? $p->image }}" alt="">@endif
                        {{ $p->label }} @isset($p->unit) · {{ $p->unit }} @endisset
                    </td>
                    <td>{{ $p->initial_qty ?? 0 }}</td><td>{{ $p->quantity ?? 0 }}</td>
                    <td>
                    @unless($finished)
                        <form class="flex flex-wrap items-center gap-2" method="post" action="{{ route('stars.prizes',$id) }}">
                            @include('stars.admin.key')
                            @method('PUT')
                            <input type="hidden" name="kind" value="{{ $p->kind }}">
                            <input type="hidden" name="expected" value="{{ $p->quantity ?? 0 }}">
                            @if($p->kind === 'physical')
                                <input type="hidden" name="product_id" value="{{ explode('/',$key)[1] }}">
                            @elseif($p->kind === 'stars')
                                <input type="hidden" name="stars_amount" value="{{ $p->stars_amount }}">
                            @else
                                <img src="/assets/stars/ui/chest_winter.png" width="58" alt="">
                                <strong>Готовність · {{ $series->filter(fn ($i) => \App\Services\Stars\Design\Artwork::url($i->asset_path))->unique('slot')->count() }}/3</strong>
                                @forelse($series as $item)
                                    <label><input type="checkbox" name="items[]" value="{{ $item->id }}" @checked($selected->contains($item->id)) @disabled($live || $spins->isNotEmpty())> {{ $item->name }}</label>
                                @empty
                                    <p>Спочатку збережіть обмін для цього заходу.</p>
                                @endforelse
                            @endif
                            <input type="number" aria-label="Новий залишок" required class="form-input w-20" name="quantity" min="0" value="{{ $p->quantity ?? 0 }}">
                            @if($live)<input class="form-input" name="reason" placeholder="Причина" required>@endif
                            <button class="btn btn-outline-primary btn-sm">Зберегти</button>
                        </form>
                    @endunless
                    </td>
                </tr>
            @endforeach
    </x-product-table>
</section>
<section class="panel table-responsive">
    <h2 class="text-lg font-semibold" id="tickets">Квитки · {{ $tickets->count() }}</h2>
    @if($window?->status !== 'closed')
        <p>Зараз квитки показано в порядку купівлі. Після закриття обміну Колесо перемішає їх і чергуватиме учнів, доки це можливо.</p>
    @endif
    <table class="table-hover table">
        <thead><tr><th>Квиток</th><th>Сплачено</th><th>Стан</th><th>Приз</th><th>Дії</th></tr></thead>
        <tbody>
        @foreach($tickets as $ticket)
            @php($spin = $spins->get($ticket->id))
            <tr>
                <td>{{ $describe($ticket) }}</td>
                <td>{{ $ticket->paid_price }} ⭐</td>
                <td>{{ ['issued'=>'Оформлено','current'=>'Зараз','next'=>'Далі','skipped'=>'Пропущено','used'=>'Використано','voided'=>'Скасовано','refunded'=>'Повернено'][$ticket->status] }}</td>
                <td>
                    @php($won = $spin ? json_decode($spin->result_json,true) : [])
                    @isset($won['thumbnail'])<img class="h-12 w-12 rounded object-contain" src="{{ $won['thumbnail'] }}" alt="">@endisset
                    {{ $won['label'] ?? '—' }} @isset($won['unit']) · {{ $won['unit'] }} @endisset
                </td>
                <td>
                    @if($spin?->claimed_at) Вручено
                    @elseif($spin?->shown_at)
                        <form method="post" action="{{ route('stars.claim',$spin->id) }}">
                            @include('stars.admin.key')
                            Очікує вручення <button class="btn btn-primary btn-sm">Забрати</button>
                        </form>
                    @elseif($event->status === 'planned' && $ticket->status === 'issued')
                        <form method="post" action="{{ route('stars.void',[$id,$ticket->id]) }}" data-confirm="Скасувати квиток №{{ $ticket->ticket_no }} і повернути зірки?">
                            @include('stars.admin.key')
                            <input class="form-input" name="reason" required placeholder="Причина виправлення">
                            <button class="btn btn-outline-danger btn-sm">Скасувати квиток</button>
                        </form>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</section>
@if($live)
    <form method="post" action="{{ $command('finish') }}" class="panel space-y-3">
        @include('stars.admin.key')
        <input type="hidden" name="preview" value="{{ $preview['preview'] }}">
        <h2 class="text-lg font-semibold">До повернення {{ $preview['count'] }} кв. · {{ $preview['total'] }} ⭐</h2>
        <p>Невручені призи · {{ count($preview['pending']) }}</p>
        @foreach($preview['pending'] as $ticket)
            <p>{{ $describe($tickets[$ticket]) }} · {{ json_decode($spins[$ticket]->result_json,true)['label'] }}</p>
        @endforeach
        <label><input type="checkbox" name="confirmed" value="1" required> Підтверджую повернення й завершення розіграшу</label>
        <button class="btn btn-danger">Завершити подію</button>
    </form>
@endif
