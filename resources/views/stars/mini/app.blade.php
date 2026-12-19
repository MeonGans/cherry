<!doctype html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Stars · Мій кабінет</title>
    <script src="https://telegram.org/js/telegram-web-app.js"></script>
    <style>
        * {box-sizing:border-box}
        body {margin:auto;max-width:38rem;padding:1rem;color:var(--tg-theme-text-color,#1e243e);background:var(--tg-theme-secondary-bg-color,#f5f5fc);font:16px/1.45 system-ui}
        section,details {border-radius:1rem;padding:1rem;background:var(--tg-theme-bg-color,white);margin:.7rem 0}
        section {background:#372766;color:white}
        section strong {font-size:1.4rem}
        select,button {background:var(--tg-theme-bg-color,white);color:inherit;border:1px solid #938db1;border-radius:.6rem;padding:.6rem;font:inherit;max-width:100%}
        h1,h2 {font-size:1.25rem}
        summary,button {cursor:pointer}
        p {overflow-wrap:anywhere}
    </style>
</head>
<body>
<p id="status">Перевіряємо вхід…</p>
<main hidden>
    <h1 id="title"></h1>
    <section><strong id="balance"></strong><div id="available"></div></section>
    <p id="note"></p>
    <h2>Моя історія</h2>
    <select id="semester" aria-label="Семестр"></select>
    <select id="filter" aria-label="Операції">
        <option value="all">Усі</option><option value="plus">Нарахування</option><option value="adjust">Коригування</option>
    </select>
    <div id="history"></div>
</main>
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
    let token, me;
    async function api(path, body) {
        const response = await fetch('/stars/mini/' + path, {
            method: body ? 'POST' : 'GET', credentials:'omit', cache:'no-store', redirect:'error',
            headers: body ? {'Content-Type':'application/json'} : {Authorization: 'Bearer ' + token},
            body: body ? JSON.stringify(body) : undefined
        });
        if (!response.ok) throw Error((await response.json()).message);
        return response.json();
    }
    function failed(error) {
        main.hidden = true;
        el('status').textContent = error.message + ' Відкрий кабінет ще раз через бота.';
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
                const correction = item.kind === 'human_adjust';
                const subjects = (d.subjects || []).filter(s => filter === 'all' || s.correction === (filter === 'adjust'));
                const extra = filter === 'all' || correction === (filter === 'adjust');
                const delta = filter === 'all' || item.kind === 'manual' ? item.delta :
                    subjects.reduce((total, s) => total+s.base_diff+s.progress_diff, 0)
                    + (extra ? d.streak_diff + d.excluded.reduce((total,s) => total+s.delta,0) : 0);
                if ((filter === 'adjust' && !correction) || (filter !== 'all' && !delta)) continue;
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
                if (item.origin_id) add(row,'button','Початковий запис').onclick = () => history(item.origin_id);
            }
            if (!list.childElementCount) add(list,'p','Тут з’являться твої операції із зірками.');
            if (id) add(list,'button','Уся історія').onclick = () => history();
        } catch(error) { failed(error); }
    }
    try {
        app?.ready();
        if (!app?.initData) throw Error('Потрібен вхід у Telegram.');
        ({token} = await api('session', {initData:app.initData}));
        me = await api('me');
        el('status').textContent = '';
        el('title').textContent = me.name+' · '+me.class;
        el('balance').textContent = 'Мій баланс — '+me.balance+' ⭐';
        el('available').textContent = 'З нього доступно на квитки в цьому семестрі — '+me.available+' ⭐';
        el('note').textContent = !me.published ? 'Нарахування за семестр ще не опубліковано' :
            me.balance < 0 ? 'Після коригування утворилася нестача. Наступні нарахування її погасять.' : '';
        for (const s of me.semesters) el('semester').add(new Option(s.name,s.id));
        el('semester').add(new Option('Весь період','all'));
        el('semester').value = me.semester;
        el('semester').onchange = el('filter').onchange = () => history();
        main.hidden = false;
        const id = new URLSearchParams(location.search).get('transaction_id');
        await history(/^[1-9][0-9]*$/.test(id) ? id : null);
    } catch(error) { failed(error); }
})();
</script>
</body>
</html>
