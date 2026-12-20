function starsWallet({el,add,set,button,state,params,api,submit,confirmAction,load,failed,message,active,date,day,time,tickets,now}) {
    const link = key => /^[1-9][0-9]*$/.test(params.get(key)) ? Number(params.get(key)) : null;
    let spin = link('spin_id'), entry = spin ? null : link('transaction_id');
    let journal = !!entry, request = 0, first = true, quantity = 1, pendingKey;
    const sign = n => (n > 0 ? '+' : '') + n;
    const marks = list => list.map(n => n ?? '–').join(' → ') || 'порожньо';
    const labels = {issued:'Оформлено',skipped:'Пропущено',voided:'Скасовано',refunded:'Повернено',used:'Використано'};
    const status = t => t.prize ? (t.claimed ? 'Вручено' : 'Очікує вручення') : labels[t.status];
    const title = t => '№' + t.number + ' · ' + (t.prize ? (t.short_name || t.prize) + ' · ' : '') + status(t);

    function gift(parent, src, name) {
        const icon = add(parent,'span','','ticket-gift');
        const img = starsArt.image(icon,src,'',() => { icon.textContent = '🎁'; });
        if (img) img.alt = name;
    }

    async function history(id) {
        const seq = ++request;
        const list = el('history');
        const filter = el('filter').value;
        const kind = !['all','plus','adjust'].includes(filter);
        const all = id || filter === 'all' || kind;
        try {
            const {items} = await api('history?' + (id ? 'transaction_id=' + id : 'semester=' + el('semester').value));
            if (seq !== request) return;
            const opened = [...list.querySelectorAll('[open]')].map(row => row.dataset.id);
            list.replaceChildren();
            for (const item of items) {
                if (!id && kind && !item.kind.startsWith(filter)) continue;
                const d = item.detail;
                const correction = item.kind === 'human_adjust' || (item.kind === 'manual' && item.delta < 0);
                const subjects = (d.subjects || []).filter(s => all || s.correction === (filter === 'adjust'));
                const extra = all || correction === (filter === 'adjust');
                const delta = all || !item.kind.startsWith('human') ? item.delta :
                    subjects.reduce((sum,s) => sum + s.base_diff + s.progress_diff,0)
                    + (extra ? d.streak_diff + d.excluded.reduce((sum,s) => sum + s.delta,0) : 0);
                if (!all && ((filter === 'adjust' && !correction) || (filter === 'plus' && delta <= 0) || !delta)) continue;
                const row = add(list,'details');
                row.dataset.id = item.id;
                row.open = !!id || opened.includes(String(item.id));
                add(row,'summary',date(item.date) + ' · ' + (item.note || (correction ? 'Коригування HUMAN' : 'Оновлення з HUMAN')) + ' · ' + sign(delta) + ' ★');
                const semester = state.me.semesters.find(s => s.id === item.semester)?.name || '';
                add(row,'p',semester + ' · Баланс за всю операцію ' + item.before + ' → ' + item.after + ' ★');
                if (d.year_start) add(row,'p','HUMAN · ' + d.term_no + ' семестр ' + d.year_start + '/' + (d.year_start+1));
                for (const s of subjects) {
                    add(row,'p',s.title + ' · ' + (s.previous_marks.length ? marks(s.previous_marks) + ' ⇒ ' : '') + marks(s.marks)
                        + ' · за оцінки ' + sign(s.base_diff) + ' · прогрес ' + sign(s.progress_diff));
                }
                if (extra && d.streak_diff) add(row,'p','Серія ' + sign(d.streak_diff) + ' ★');
                if (extra) for (const s of d.excluded || []) add(row,'p',s.title + ' · вилучено ' + sign(s.delta));
                for (const line of d.lines || []) add(row,'p',line.name + ' · ' + line.base_price + ' ★ −' + line.percent_off + '% · ' + line.paid_price + ' ★');
                for (const t of state.pass.tickets) {
                    if ([t.purchase_id,t.refund_id,t.reward_id].includes(item.id)) add(row,'p',title(t));
                }
                if (item.origin_id) button(row,'Початковий запис',() => { entry = item.origin_id; history(entry); });
            }
            if (!list.childElementCount) add(list,'p','Тут з’являться твої операції із зірками.');
            if (id) button(list,'Уся історія',() => select(true));
        } catch (error) {
            if (error.status !== 404) return failed(error);
            set('history','Запис недоступний.');
            button(list,'Уся історія',() => select(true));
        }
    }
    function exchange(card, offer) {
        const line = add(card,'div','','row perforated');
        const info = add(line,'div');
        add(info,'strong',offer.ticket_price + ' ★ за квиток');
        add(info,'small','Доступно ще ' + tickets(offer.available));
        if (state.me.available !== state.profile.balance || !offer.available) {
            add(info,'small','З балансу ' + state.profile.balance + ' ★ на обмін доступно ' + state.me.available + ' ★ за лімітом семестру.');
        }
        if (!offer.available) {
            add(card,'p','Доступних зірок поки не вистачає на квиток.');
            return;
        }
        const stepper = add(line,'div','','stepper');
        const minus = button(stepper,'−',() => change(-1));
        const qty = add(stepper,'input');
        Object.assign(qty,{type:'number',min:1,max:offer.available,value:Math.min(quantity,offer.available),required:true});
        qty.setAttribute('aria-label','Кількість квитків');
        const plus = button(stepper,'+',() => change(1));
        const buy = button(card,'',checkout,'primary');
        function change(n) {
            qty.value = Math.max(1,Math.min(offer.available,Number(qty.value) + n));
            totals();
        }
        function totals() {
            const valid = qty.validity.valid;
            quantity = valid ? Number(qty.value) : 1;
            minus.disabled = quantity <= 1;
            plus.disabled = quantity >= offer.available;
            buy.disabled = !valid;
            buy.textContent = valid ? 'Обміняти ' + quantity * offer.ticket_price + ' ★ на ' + tickets(quantity) : 'Від 1 до ' + offer.available;
        }
        qty.oninput = totals;
        totals();
        function checkout() {
            if (!qty.reportValidity()) return;
            const order = {quantity,version:offer.version,ticket_price:offer.ticket_price};
            const sum = order.quantity * order.ticket_price;
            const balance = state.profile.balance;
            confirmAction('Підтвердити обмін?', box => {
                add(box,'p',order.quantity + ' × ' + order.ticket_price + ' ★ = ' + sum + ' ★');
                add(box,'strong','Залишиться ' + (balance - sum) + ' ★');
                add(box,'p','Самостійно скасувати обмін не можна.');
            },'Обміняти за ' + sum + ' ★',async key => {
                if (pendingKey !== key && (Date.parse(offer.closes_at.replace(' ','T')) <= now()
                    || !state.pass.offer?.open || state.profile.balance !== balance)) {
                    el('confirm').close();
                    await load().catch(failed);
                    message('Умови обміну змінилися. Зірки не списано.');
                    return;
                }
                pendingKey = key;
                submit('exchanges/' + offer.id + '/tickets',order,async result => {
                    quantity = 1;
                    pendingKey = null;
                    await load();
                    message('Оформлено ' + result.tickets.map(t => '№' + t.number).join(', ') + ' · ' + result.total + ' ★');
                },key);
            });
        }
    }

    function render() {
        const {offer,pending,rehearsal,tickets:rows} = state.pass;
        const box = el('tickets');
        const opened = [...box.querySelectorAll('[open]')].map(row => row.dataset.key);
        box.replaceChildren();
        if (rehearsal) {
            const demo = add(box,'div','','card');
            add(demo,'strong','РЕПЕТИЦІЯ · Тестовий квиток №' + rehearsal.number);
            if (rehearsal.thumbnail) gift(demo,rehearsal.thumbnail,rehearsal.label);
            if (rehearsal.unit) add(demo,'small',rehearsal.unit);
            add(demo,'p',rehearsal.label ? 'Тестовий виграш · ' + rehearsal.label + (rehearsal.claimed ? ' · Видачу підтверджено' : '') : 'Очікуємо результат');
            add(demo,'small','Справжні квитки, баланс і призи не змінюються.');
        }
        const event = offer?.open ? offer : pending || offer;
        const card = add(box,'div','','card ticket-card');
        const row = add(card,'div','','row');
        add(row,'strong',event?.open ? 'Обмін відкрито' : event && !event.closed ? 'Обмін заплановано' : 'Обмін закрито','pill');
        if (event) add(row,'small',day(event.event_at));
        const stub = add(card,'div','','stub');
        starsArt.image(stub,'/assets/stars/ui/ticket_gold.png');
        const info = add(stub,'div');
        add(info,'small',event?.event || 'Мої квитки');
        add(info,'b',tickets(event?.count ?? rows.length));
        if (event) add(info,'small',event.open ? 'Обмін до ' + date(event.closes_at) + ' за Києвом' :
            event.closed ? 'Купівлю завершено' : 'Початок ' + date(event.opens_at) + ' за Києвом');
        if (event?.open) exchange(card,event);
        else if (pending) add(card,'p',pending.count ? 'Очне Колесо · один квиток дає одне обертання.' : 'На цей захід у тебе немає квитків.');
        else if (!rows.length) add(card,'p','У тебе поки немає квитків.');
        let last, target;
        for (const t of rows) {
            if (last !== t.event_id) add(box,'h3',t.event);
            last = t.event_id;
            const detail = add(box,'details');
            detail.dataset.key = t.event_id + '/' + t.number;
            const physical = t.kind === 'physical' && t.prize;
            if (physical) {
                const summary = add(detail,'summary','','ticket-win');
                gift(summary,t.asset,t.prize);
                const info = add(summary,'span',title(t));
                if (!t.claimed) add(info,'small','Забери приз у вчителя');
                add(detail,'p',t.prize + (t.unit ? ' · ' + t.unit : ''));
            } else add(detail,'summary',title(t));
            add(detail,'p',date(t.date) + ' · ' + t.price + ' ★');
            if (!physical && t.asset) starsArt.image(detail,t.asset,'prize-image');
            if (!physical && t.prize) add(detail,'p',
                t.kind === 'chest' ? 'Предмет уже у твоїй колекції.' : 'Зірки вже на балансі.');
            if (t.refund != null) add(detail,'p','Повернено ' + t.refund + ' ★');
            detail.open = opened.includes(detail.dataset.key);
            if (spin && t.spin_id === spin) {
                detail.open = true;
                target = detail;
            }
        }
        if (spin && !target) add(box,'p','Запис недоступний.');
        if (target) requestAnimationFrame(() => target.scrollIntoView({block:'center'}));
        spin = null;
    }
    function show() {
        el('journal').hidden = !journal;
        el('tickets').hidden = journal;
        active(el('myTickets'),!journal);
        active(el('myHistory'),journal);
        if (journal) history(entry); else render();
    }
    function select(value,id = null) {
        journal = value;
        entry = id;
        if (!el('wallet').hidden) show();
    }
    function update() {
        const field = el('semester'), value = field.value;
        field.replaceChildren();
        for (const s of state.me.semesters) field.add(new Option(s.name,s.id));
        field.add(new Option('Весь період','all'));
        field.value = first ? state.me.semester : value;
        first = false;
    }
    el('myTickets').onclick = () => select(false);
    el('myHistory').onclick = el('semester').onchange = el('filter').onchange = () => select(true);
    return {update,show,select,status};
}
