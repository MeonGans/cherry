async function starsMini() {
    const app = window.Telegram?.WebApp;
    const {compose, image, create} = starsArt;
    const el = id => document.getElementById(id);
    const main = document.querySelector('main');
    const add = (parent, tag, text, cls) => create(parent, tag, cls, text);
    const set = (id, text) => el(id).textContent = text ?? '';
    const button = (box, text, action, cls) => {
        const b = add(box, 'button', text, cls);
        b.onclick = action;
        return b;
    };
    const params = new URLSearchParams(location.search);
    let page = params.has('spin_id') || params.has('transaction_id') || params.get('tab') === 'tickets'
        ? 'wallet' : params.get('tab') === 'games' ? 'games' : 'home';
    const state = {busy:false, sound:true, motion:true};
    let zone = 'Europe/Kyiv';
    try { new Intl.DateTimeFormat('uk-UA', {timeZone:zone}); } catch { zone = 'Europe/Kiev'; }
    const date = (stamp, options = {dateStyle:'short',timeStyle:'short'}) =>
        new Date(typeof stamp === 'string' ? stamp.replace(' ', 'T') : stamp).toLocaleString('uk-UA', {timeZone:zone, ...options});
    const day = stamp => date(stamp, {day:'numeric',month:'long'});
    const time = stamp => date(stamp, {hour:'2-digit',minute:'2-digit'});
    const plurals = new Intl.PluralRules('uk');
    const count = (n, words) => n + ' ' + words[({one:0,few:1})[plurals.select(n)] ?? 2];
    const tickets = n => count(n, ['квиток','квитки','квитків']);
    const active = (b, v) => b.setAttribute('aria-pressed', String(v));
    const message = text => {
        set('feedback', text);
        if (text) el('feedback').scrollIntoView({block:'nearest'});
    };
    let token, pauseTimer, refreshTimer, closed = false, serverDelta = 0, refreshId = 0;
    const now = () => Date.now() + serverDelta;

    function hideApp() {
        main.hidden = true;
        document.querySelectorAll('dialog[open]').forEach(d => d.close());
        clearTimeout(refreshTimer);
        game.stop();
    }
    function pause() {
        closed = true;
        hideApp();
        set('status','Оновлюємо Stars до 00:15 за Києвом. Потім відкрий кабінет ще раз через бота.');
    }
    async function api(path, body, key) {
        if (closed) throw Error('Перерва');
        const start = performance.now();
        const response = await fetch(document.body.dataset.api + path, {
            method:body ? 'POST' : 'GET', credentials:'omit', cache:'no-store', redirect:'error',
            headers:{Accept:'application/json', ...(body ? {'Content-Type':'application/json'} : {}),
                ...(token ? {Authorization:'Bearer ' + token} : {}), ...(key ? {'Idempotency-Key':key} : {})},
            body:body ? JSON.stringify(body) : undefined
        });
        const data = await response.json();
        if (data.code === 'maintenance' || response.status === 503) pause();
        const server = Number(response.headers.get('X-Stars-Now'));
        const remaining = Number(response.headers.get('X-Stars-Break')) - server;
        if (remaining > 0 && !closed) {
            serverDelta = server - Date.now();
            clearTimeout(pauseTimer);
            pauseTimer = setTimeout(pause, Math.max(0, remaining - (performance.now() - start)));
        }
        if (closed) throw Error('Перерва');
        if (!response.ok || data.drawing) throw Object.assign(Error(data.message), {drawing:data.drawing,status:response.status});
        return data;
    }
    function failed(error) {
        if (closed) return;
        hideApp();
        set('status', error.drawing ? error.message : (error.message || 'Помилка входу.') + ' Відкрий кабінет ще раз через бота.');
        if (error.drawing) refreshTimer = setTimeout(() => load().catch(failed), 4000);
    }

    function backState() {
        const enabled = document.querySelector('dialog[open]') || page !== 'home';
        if (enabled) app?.BackButton?.show?.(); else app?.BackButton?.hide?.();
    }
    function modal(dialog) {
        const focus = document.activeElement;
        dialog.onclose = () => { focus?.focus({preventScroll:true}); backState(); };
        dialog.showModal();
        backState();
    }
    function back() {
        if (state.busy) return;
        const dialog = document.querySelector('dialog[open]');
        if (dialog === el('classroom') && !el('guest').hidden && !el('toList').hidden) return el('toList').click();
        if (dialog) return dialog.close();
        if (page === 'games' && !el('field').hidden) return game.leave(game.library);
        if (page === 'shop' && wardrobe.back()) return;
        open('home');
    }
    document.querySelectorAll('dialog').forEach(d => {
        d.oncancel = e => { e.preventDefault(); back(); };
        d.querySelectorAll('[data-close]').forEach(b => b.onclick = () => { if (!state.busy) d.close(); });
    });

    async function submit(path, body, done, key = crypto.randomUUID()) {
        if (state.busy) return;
        state.busy = true;
        main.inert = true;
        el('approve').disabled = true;
        try {
            let result;
            try { result = await api(path, body, key); }
            catch (e) {
                if (e.status || e.drawing) throw e;
                result = await api(path, body, key);
            }
            if (el('confirm').open) el('confirm').close();
            await done(result);
        } catch (e) {
            if (e.drawing || [401,403].includes(e.status)) return failed(e);
            if (path === 'notifications') {
                set('settingsError', e.message || 'Не вдалося зберегти. Спробуй знову.');
            } else if ([409,422].includes(e.status)) {
                if (el('confirm').open) el('confirm').close();
                if (path.startsWith('fireflies')) game.stop();
                await load().catch(failed);
                message('Дані змінилися. Перевір оновлений баланс, ціни й час обміну.');
            } else if (el('confirm').open) {
                el('approve').textContent = 'Повторити запит';
                set('confirmError','Немає підтвердження. Повтори цей запит, щоб перевірити результат.');
            } else failed(e);
        } finally {
            state.busy = false;
            main.inert = false;
            el('approve').disabled = false;
        }
    }
    function confirmAction(title, describe, buttonText, action, cancel = 'Назад') {
        const box = el('summary');
        box.replaceChildren();
        add(box,'h2',title);
        describe(box);
        add(box,'p','').id = 'confirmError';
        set('back',cancel);
        set('approve',buttonText);
        const key = crypto.randomUUID();
        el('approve').onclick = () => action(key);
        modal(el('confirm'));
    }
    const ctx = {el,add,set,button,state,params,api,submit,confirmAction,load,failed,open,message,active,date,day,time,tickets,count,now};
    const wardrobe = starsWardrobe(ctx), wallet = starsWallet(ctx), game = starsFireflies(ctx);
    function open(next, reset = true) {
        if (game.playing() && next !== 'games') return game.leave(() => open(next));
        const changed = page !== next;
        if (changed) message('');
        page = next;
        document.querySelectorAll('nav [data-page]').forEach(b => active(b, b.dataset.page === page));
        for (const id of ['home','wallet','games']) el(id).hidden = id !== page;
        el('wardrobe').hidden = !['account','shop'].includes(page);
        el('personal').hidden = page !== 'account';
        if (!el('wardrobe').hidden) wardrobe.render(page, changed);
        if (page === 'games' && changed) game.library();
        if (page === 'wallet') wallet.show();
        if (reset) window.scrollTo(0,0);
        backState();
    }
    document.querySelectorAll('[data-page]').forEach(b => b.onclick = () => { if (!state.busy) open(b.dataset.page); });
    el('goTickets').onclick = () => { wallet.select(false); open('wallet'); };
    el('goPlay').onclick = () => { open('games'); game.startScreen(); };
    el('refresh').onclick = () => load().catch(failed);

    const earnings = el('earnings');
    el('balance').onclick = () => {
        modal(earnings);
        earnings.querySelector('.earning-rules').scrollTop = 0;
        game.pausePreview(earnings);
    };
    earnings.onclick = e => {
        if (e.target !== earnings) return;
        const box = earnings.getBoundingClientRect();
        if (e.clientY < box.top || e.clientX < box.left || e.clientX > box.right || e.clientY > box.bottom) {
            earnings.close();
        }
    };
    function earningWeek(g) {
        const active = g.mode === 'active';
        set('earningPoints', active ? '+' + (g.earned || g.limit) + ' ★' : '');
        const promo = g.promotion ? g.promotion.name + ' ×' + g.promotion.multiplier + ' · ' : '';
        const status = g.earned ? '✓ Бонус отримано' : 'Бонус доступний';
        set('earningWeek', active ? promo + status : game.goal());
    }

    function prefs() {
        try {
            const saved = JSON.parse(localStorage.getItem('stars.' + state.me.preferences_key));
            state.sound = saved?.sound !== false;
            state.motion = saved?.motion !== false;
        } catch { /* Storage may be disabled inside a webview. */ }
        document.documentElement.classList.toggle('still', !state.motion);
    }
    el('gear').onclick = () => {
        for (const [key, value] of Object.entries(state.profile.notifications)) el(key).checked = value;
        el('sound').checked = state.sound;
        el('motion').checked = state.motion;
        set('settingsError','');
        modal(el('settings'));
    };
    el('preferences').onclick = () => submit('notifications', {
        notify_awards:el('notify_awards').checked, notify_tickets:el('notify_tickets').checked
    }, result => {
        state.profile.notifications = result;
        state.sound = el('sound').checked;
        state.motion = el('motion').checked;
        document.documentElement.classList.toggle('still', !state.motion);
        try { localStorage.setItem('stars.' + state.me.preferences_key, JSON.stringify({sound:state.sound,motion:state.motion})); }
        catch { set('settingsError','Сповіщення збережено. Пристрій не дозволяє зберегти звук і рух.'); return; }
        el('settings').close();
        message('Налаштування збережено.');
    });

    const dialog = el('classroom'), grid = el('classGrid'), search = el('searchName');
    let members = [], guestRequest = 0, origin, scroll;
    function list() {
        grid.replaceChildren();
        const query = search.value.trim().toLocaleLowerCase('uk');
        for (const m of members.filter(m => m.name.toLocaleLowerCase('uk').includes(query))) {
            const b = button(grid, '', () => guest(m.key, b));
            const img = image(b, m.avatar, '', () => add(b,'span','✦'));
            if (img) img.loading = 'lazy';
            add(b,'span',m.name);
        }
        if (!grid.childElementCount) add(grid,'p',members.length ? 'Збігів немає.' : 'Інших профілів поки немає.');
    }
    search.oninput = list;
    async function directory() {
        const id = ++guestRequest;
        el('directory').hidden = false;
        el('guest').hidden = true;
        search.value = '';
        search.disabled = true;
        set('className','Мій клас · ' + state.me.class);
        set('classGrid','Завантажуємо…');
        if (!dialog.open) modal(dialog);
        try {
            const result = await api('classmates');
            if (id !== guestRequest) return;
            members = result.members.sort((a,b) => a.name.localeCompare(b.name,'uk'));
            search.disabled = false;
            list();
        } catch (e) {
            if (e.drawing || [401,403].includes(e.status)) return failed(e);
            set('classGrid','Не вдалося завантажити.');
            button(grid,'Повторити',directory);
        }
    }
    async function guest(key, b) {
        const id = ++guestRequest;
        origin = b;
        if (!el('directory').hidden) scroll = grid.scrollTop;
        el('directory').hidden = true;
        el('guest').hidden = false;
        el('toList').hidden = !key;
        el('guestLook').hidden = true;
        set('guestName','');
        set('guestStatus','Завантажуємо…');
        set('className',state.me.class);
        if (!dialog.open) modal(dialog);
        if (key) el('toList').focus();
        try {
            const look = await api(key ? 'classmates/' + key : 'profile/preview');
            if (id !== guestRequest) return;
            set('guestName',look.name);
            set('guestStatus','');
            el('guestLook').hidden = false;
            compose(el('guestLook'), look);
        } catch (e) {
            if (id !== guestRequest) return;
            if (e.drawing || [401,403].includes(e.status)) return failed(e);
            set('guestStatus','Профіль недоступний. ');
            button(el('guestStatus'),'Повторити',() => guest(key,b));
        }
    }
    el('toList').onclick = () => {
        guestRequest++;
        el('guest').hidden = true;
        el('directory').hidden = false;
        set('className','Мій клас · ' + state.me.class);
        grid.scrollTop = scroll;
        origin?.focus({preventScroll:true});
    };
    el('classLink').onclick = directory;
    el('preview').onclick = () => guest();

    function home() {
        const {me,profile,pass} = state;
        const g = profile.game;
        const {theme,welcome} = me.appearance;
        document.documentElement.dataset.theme = ['day','mint'].includes(theme) ? theme : 'night';
        set('title',me.class);
        set('balance',profile.balance + ' ★');
        const stars = count(profile.balance,['зірка','зірки','зірок']);
        el('balance').setAttribute('aria-label','Баланс ' + stars + '. Як заробити зірки?');
        earningWeek(g);
        set('hello',me.first_name || 'Мій профіль');
        el('subtitle').hidden = !me.first_name;
        set('note',!me.published ? 'Нарахування за семестр ще не опубліковано' :
            me.balance < 0 ? 'Після коригування утворилася нестача. Наступні нарахування її погасять.' : '');
        const banner = el('welcome');
        banner.hidden = !welcome;
        banner.replaceChildren();
        if (welcome) {
            if (welcome.asset) image(banner,welcome.asset);
            add(banner,'strong',welcome.title);
            if (welcome.text) add(banner,'p',welcome.text);
        }
        wardrobe.portrait(el('portrait'),profile.slots);
        const event = pass.offer?.open ? pass.offer : pass.pending;
        el('event').hidden = !event;
        const credit = el('credit'), entry = me.last_credit;
        credit.hidden = !!event || !entry;
        if (event) {
            set('when',day(event.event_at));
            set('quantity',tickets(event.count));
            const closing = day(event.closes_at) === day(event.event_at) ? time(event.closes_at) : date(event.closes_at);
            set('deadline',event.open ? 'Обмін до ' + closing : 'Обмін закрито');
            const win = pass.tickets.find(t => t.event_id === event.event_id && t.prize);
            set('available',event.open ? (me.available !== profile.balance ? 'Доступно на обмін ' + me.available + ' ★ · ' : '') +
                'Ще можна взяти ' + tickets(event.available) + ' по ' + event.ticket_price + ' ★' :
                win ? win.prize + ' · ' + wallet.status(win) : event.count ? 'Очікуємо на результат Колеса' : 'Квитків на цей захід немає.');
        } else if (entry) {
            credit.replaceChildren();
            add(credit,'small','Останнє нарахування');
            const row = add(credit,'div','','row');
            const reason = add(row,'div');
            add(reason,'b',entry.note || 'Нарахування HUMAN');
            if (entry.subject) add(reason,'small',entry.subject + (entry.mark != null ? ' · ' + entry.mark : ''));
            add(row,'strong','+' + entry.delta + ' ★','gold');
            button(row,'Історія',() => { wallet.select(true,entry.id); open('wallet'); });
        }
        const combo = el('combo'), promo = g.promotion;
        combo.hidden = !promo;
        combo.replaceChildren();
        if (promo) {
            add(combo,'strong','×' + promo.multiplier);
            const text = add(combo,'div');
            add(text,'b',promo.name);
            add(text,'small','Подвійна нагорода за ігри');
            add(text,'small',day(promo.start) + ' – ' + day(new Date(promo.end).getTime() - 1));
        }
        set('best','Рекорд · ' + game.record(g.record));
        set('bonus',game.goal());
    }

    async function load() {
        const request = ++refreshId;
        clearTimeout(refreshTimer);
        const me = await api('me');
        const [profile,pass] = await Promise.all([api('profile'),api('tickets')]);
        if (closed || request !== refreshId) return;
        Object.assign(state,{me,profile,pass});
        set('status','');
        prefs();
        wardrobe.update();
        game.update();
        wallet.update();
        home();
        main.hidden = document.hidden;
        open(page,false);
        clearTimeout(refreshTimer);
        const deadlines = [pass.offer?.opens_at,pass.offer?.closes_at,me.appearance.next,...profile.items.map(i => i.until)]
            .filter(Boolean).map(x => Date.parse(x.replace(' ','T')) - now()).filter(n => n > 0);
        refreshTimer = setTimeout(refresh, Math.min(pass.pending ? 8000 : 60000, ...deadlines) + 100);
    }
    function refresh() {
        if (closed || document.hidden) return;
        if (state.busy) { refreshTimer = setTimeout(refresh,1000); return; }
        load().catch(failed);
    }
    try {
        app?.ready?.();
        if (!app?.initData) throw Error('Потрібен вхід у Telegram.');
        ({token} = await api('session',{initData:app.initData}));
        app.BackButton?.onClick?.(back);
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) { main.hidden = true; clearTimeout(refreshTimer); }
            else refresh();
        });
        await load();
    } catch (e) { failed(e); }
}
starsMini();
