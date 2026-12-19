<!doctype html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Stars · Мій кабінет</title>
    @if(isset($localInitData) && app()->environment('local', 'testing') && PHP_SAPI === 'cli-server')
        <script>window.Telegram = {WebApp:{initData:@json($localInitData)}};</script>
    @else
        <script src="https://telegram.org/js/telegram-web-app.js"></script>
    @endif
    <style>
        * {box-sizing:border-box}
        body {margin:auto;max-width:38rem;padding:1rem;color:var(--tg-theme-text-color,#1e243e);background:var(--tg-theme-secondary-bg-color,#f5f5fc);font:16px/1.45 system-ui}
        section,details {border-radius:1rem;padding:1rem;background:var(--tg-theme-bg-color,white);margin:.7rem 0}
        section {background:#372766;color:white}
        section strong {font-size:1.4rem}
        select,button,input {background:var(--tg-theme-bg-color,white);color:inherit;border:1px solid #938db1;border-radius:.6rem;padding:.6rem;font:inherit;max-width:100%}
        h1,h2 {font-size:1.25rem}
        summary,button {cursor:pointer}
        p {overflow-wrap:anywhere}
    </style>
    <link rel="stylesheet" href="/assets/{{ config('stars.lab') && is_file(public_path('assets/stars-test/mini.css')) ? 'stars-test' : 'stars' }}/mini.css">
</head>
<body>
@if(config('stars.lab'))<strong style="background:#ffd760;color:#302055;padding:4px">TEST · Тестовий клас</strong>@endif
<p id="status">Перевіряємо вхід…</p>
<main hidden>
    <h1 id="title"></h1>
    <section><strong id="balance"></strong><div id="available"></div></section>
    <p id="note"></p>
    <nav aria-label="Мій кабінет">
        <button data-page="account">Профіль</button><button data-page="shop">Магазин</button>
        <button data-page="games">Ігри</button><button data-page="wallet">Квитки й історія</button>
    </nav>
    <p id="feedback" role="status"></p>
    <div id="wardrobe">
        <div id="look" class="look"></div>
        <div id="personal">
            <p id="lifetime"></p>
            <div id="awards"></div>
            <details><summary>Налаштування сповіщень</summary>
                <label><input id="notify_awards" type="checkbox"> Нарахування, виграші та коригування</label>
                <label><input id="notify_tickets" type="checkbox"> Нагадування про квитки</label>
                <button id="preferences">Зберегти налаштування</button>
            </details>
        </div>
        <h2 id="catalog-title"></h2>
        <div id="tabs"></div>
        <div id="goods"></div>
        <div id="cart"></div>
        <button id="save">Зберегти вигляд</button> <button id="reset">Скинути примірку</button>
    </div>
    <div id="games" hidden>
        <div class="forest">
            <h2>Світлячки · Ліс духів</h2>
            <p id="limit"></p>
            <p id="signal" aria-live="polite">Запам’ятай спалахи й повтори їх у тому ж порядку.</p>
            <div id="glade" hidden></div>
            <button id="play">Грати</button> <button id="exit" hidden>Вийти</button>
            <label><input type="checkbox" id="sound"> Звук</label>
        </div>
        @foreach(['Битва розумів','Битва за рифи','Робот-кур’єр'] as $game)
            <div class="soon">{{ $game }} · В розробці</div>
        @endforeach
    </div>
    <div id="wallet" hidden>
    <h2>Мої квитки</h2>
    <div id="tickets"></div>
    <button id="refresh">Оновити</button>
    <h2>Моя історія</h2>
    <select id="semester" aria-label="Семестр"></select>
    <select id="filter" aria-label="Операції">
        <option value="all">Усі</option><option value="plus">Нарахування</option><option value="adjust">Коригування</option>
    </select>
    <div id="history"></div>
    </div>
</main>
<script src="/assets/{{ config('stars.lab') && is_file(public_path('assets/stars-test/mini.js')) ? 'stars-test' : 'stars' }}/mini.js"></script>
<script>
(async () => {
    const app = window.Telegram?.WebApp;
    const el = id => document.getElementById(id);
    const main = document.querySelector('main');
    const sign = n => (n > 0 ? '+' : '') + n;
    let kyiv = 'Europe/Kyiv';
    try { new Intl.DateTimeFormat('uk-UA', {timeZone:kyiv}); } catch { kyiv = 'Europe/Kiev'; }
    const marks = list => list.map(n => n ?? '–').join(' → ') || 'порожньо';
    const add = (parent, tag, text) => {
        const node = document.createElement(tag);
        node.textContent = text;
        parent.append(node);
        return node;
    };
    let token, me, timer, closed=false;
    function pause() {
        closed=true;
        main.hidden=true;
        el('status').textContent='Оновлюємо Stars до 00:15 за Києвом. Потім відкрий кабінет ще раз через бота.';
        mini.stop();
    }
    const mini = starsMini({el,api,add,load,failed});
    async function api(path, body, key) {
        if (closed) throw Error('Перерва');
        const start = performance.now();
        const response = await fetch('/{{ config('stars.lab') ? 'stars-test' : 'stars' }}/mini/' + path, {
            method: body ? 'POST' : 'GET', credentials:'omit', cache:'no-store', redirect:'error',
            headers: {...(body ? {'Content-Type':'application/json'} : {}), ...(token ? {Authorization: 'Bearer ' + token} : {}),
                ...(key ? {'Idempotency-Key':key} : {})},
            body: body ? JSON.stringify(body) : undefined
        });
        const data = await response.json();
        if (data.code==='maintenance' || response.status===503) pause();
        const remaining = Number(response.headers.get('X-Stars-Break'))-Number(response.headers.get('X-Stars-Now'));
        if (remaining>0 && !closed) {
            clearTimeout(timer);
            timer=setTimeout(pause, Math.max(0,remaining-(performance.now()-start)));
        }
        if (closed) throw Error('Перерва');
        if (!response.ok || data.drawing) throw Object.assign(Error(data.message), {drawing:data.drawing, status:response.status});
        return data;
    }
    function failed(error) {
        if (closed) return;
        main.hidden = true;
        if (error.drawing) {
            el('status').textContent = error.message;
            setTimeout(() => load().catch(failed), 4000);
        } else el('status').textContent = error.message + ' Відкрий кабінет ще раз через бота.';
    }
    const label = id => me.semesters.find(s => s.id === id)?.name || '';
    async function history(id) {
        try {
            const {items} = await api('history?' + (id ? 'transaction_id='+id : 'semester='+el('semester').value));
            const list = el('history');
            list.replaceChildren();
            const filter = id ? 'all' : el('filter').value;
            for (const item of items) {
                const d = item.detail;
                const correction = item.kind === 'human_adjust' || (item.kind === 'manual' && item.delta < 0);
                const subjects = (d.subjects || []).filter(s => filter === 'all' || s.correction === (filter === 'adjust'));
                const extra = filter === 'all' || correction === (filter === 'adjust');
                const delta = filter === 'all' || !item.kind.startsWith('human') ? item.delta :
                    subjects.reduce((total, s) => total+s.base_diff+s.progress_diff, 0)
                    + (extra ? d.streak_diff + d.excluded.reduce((total,s) => total+s.delta,0) : 0);
                if ((filter === 'adjust' && !correction) || (filter === 'plus' && delta <= 0) || (filter !== 'all' && !delta)) continue;
                const row = add(list,'details','');
                row.open = !!id;
                const date = new Date(item.date).toLocaleString('uk-UA', {timeZone:kyiv});
                add(row,'summary', date+' · '+(item.note || (correction ? 'Коригування HUMAN' : 'Оновлення з HUMAN'))+' · '+sign(delta)+' ⭐');
                add(row,'p',label(item.semester)+' · Баланс за всю операцію '+item.before+' → '+item.after+' ⭐');
                if (d.year_start) add(row,'p','HUMAN · '+d.term_no+' семестр '+d.year_start+'/'+(d.year_start+1));
                for (const s of subjects) {
                    add(row,'p',s.title+' · '+(s.previous_marks.length ? marks(s.previous_marks)+' ⇒ ' : '')+marks(s.marks)
                        +' · за оцінки '+sign(s.base_diff)+' · прогрес '+sign(s.progress_diff));
                }
                if (extra && d.streak_diff) add(row,'p','Серія '+sign(d.streak_diff)+' ⭐');
                if (extra) for (const s of d.excluded || []) add(row,'p',s.title+' · вилучено '+sign(s.delta));
                for (const line of d.lines || []) add(row,'p',line.name+' · '+line.base_price+' ⭐ −'+line.percent_off+'% · '+line.paid_price+' ⭐');
                if (item.origin_id) add(row,'button','Початковий запис').onclick = () => history(item.origin_id);
            }
            if (!list.childElementCount) add(list,'p','Тут з’являться твої операції із зірками.');
            if (id) add(list,'button','Уся історія').onclick = () => history();
        } catch(error) { failed(error); }
    }
    const local = date => new Date(date).toLocaleString('uk-UA',{timeZone:kyiv});
    let pending;
    async function tickets() {
        const {offer,tickets,rehearsal} = await api('tickets');
        const box = el('tickets');
        box.replaceChildren();
        if (rehearsal) {
            const demo = add(box,'div','');
            add(demo,'strong','РЕПЕТИЦІЯ · Тестовий квиток №'+rehearsal.number);
            add(demo,'p',rehearsal.label ? 'Тестовий виграш · '+rehearsal.label+(rehearsal.claimed ? ' · Видачу підтверджено' : '') : 'Очікуємо результат');
            add(demo,'p','Справжні квитки, баланс і призи не змінюються.');
        }
        if (offer) {
            add(box,'strong',offer.event+' · '+offer.ticket_price+' ⭐ за квиток');
            add(box,'p','Оформлено '+offer.count+' · ще можна купити '+offer.available);
            add(box,'p',(offer.open ? 'Обмін відкрито' : 'Обмін закрито')+' · '+local(offer.opens_at)+' — '+local(offer.closes_at)+' за Києвом');
        } else add(box,'p','Обмін закрито');
        if (offer?.available || pending) {
            const qty = add(box,'input','');
            qty.type = 'number';
            qty.min = 1;
            qty.max = offer?.available || 0;
            qty.value = pending?.body.quantity || 1;
            qty.required = true;
            qty.setAttribute('aria-label','Кількість квитків');
            const buy = add(box,'button', pending ? 'Повторити запит' : 'Купити');
            const message = add(box,'p','');
            qty.disabled = !!pending;
            buy.onclick = async () => {
                if (!pending) {
                    if (!qty.reportValidity()) return;
                    const quantity = Number(qty.value);
                    if (!confirm('Купити '+quantity+' кв. за '+(quantity*offer.ticket_price)+' ⭐?')) return;
                    pending = {id:offer.id,key:crypto.randomUUID(),body:{quantity,version:offer.version,ticket_price:offer.ticket_price}};
                }
                qty.disabled = buy.disabled = el('refresh').disabled = true;
                try {
                    await api('exchanges/'+pending.id+'/tickets',pending.body,pending.key);
                    pending = null;
                    await load();
                } catch (error) {
                    if (!pending || error.drawing) return failed(error);
                    if (error.status === 409 || error.status === 422) {
                        pending = null;
                        message.textContent = 'Перевір ціну, доступні зірки й час обміну. Онови дані.';
                    } else {
                        message.textContent = 'Підтвердження не отримано.';
                        buy.textContent = 'Повторити запит';
                        buy.disabled = false;
                    }
                } finally { el('refresh').disabled = false; }
            };
        }
        const labels = {issued:'Оформлено',skipped:'Пропущено',voided:'Скасовано',refunded:'Повернено'};
        for (const t of tickets) {
            const row = add(box,'details','');
            add(row,'summary',t.event+' · №'+t.number+' · '+(t.prize || labels[t.status]));
            add(row,'p',local(t.date)+' · '+t.price+' ⭐');
            if (t.prize) add(row,'p',t.claimed ? 'Вручено' : 'Очікує вручення');
            if (t.spin_id && String(t.spin_id) === new URLSearchParams(location.search).get('spin_id')) row.open = true;
        }
    }
    async function load() {
        me = await api('me');
        el('status').textContent = '';
        el('title').textContent = me.name+' · '+me.class;
        el('balance').textContent = 'Мій баланс — '+me.balance+' ⭐';
        el('available').textContent = 'З нього доступно на квитки в цьому семестрі — '+me.available+' ⭐';
        el('note').textContent = !me.published ? 'Нарахування за семестр ще не опубліковано' :
            me.balance < 0 ? 'Після коригування утворилася нестача. Наступні нарахування її погасять.' : '';
        el('semester').replaceChildren();
        for (const s of me.semesters) el('semester').add(new Option(s.name,s.id));
        el('semester').add(new Option('Весь період','all'));
        el('semester').value = me.semester;
        el('semester').onchange = el('filter').onchange = () => history();
        await mini.refresh();
        await tickets();
        main.hidden = closed;
        const id = new URLSearchParams(location.search).get('transaction_id');
        await history(/^[1-9][0-9]*$/.test(id) ? id : null);
    }
    try {
        app?.ready?.();
        if (!app?.initData) throw Error('Потрібен вхід у Telegram.');
        ({token} = await api('session', {initData:app.initData}));
        el('refresh').onclick = () => load().catch(failed);
        document.addEventListener('visibilitychange', async () => {
            main.hidden=true;
            if (!document.hidden && !closed) {
                try { await api('me'); main.hidden=closed; } catch(error) { failed(error); }
            }
        });
        await load();
    } catch(error) { failed(error); }
})();
</script>
</body>
</html>
