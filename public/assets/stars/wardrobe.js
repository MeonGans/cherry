function starsWardrobe({el,add,set,button,state,submit,confirmAction,load,message,active,date,count}) {
    let page, slots, items, category, collection, saved;
    const checked = new Set();
    const labels = {avatar:'Аватари',frame:'Рамки',background:'Фони'};
    const price = i => i.paid_price + ' ★';
    const selected = () => Object.values(slots).map(id => items[id]);
    const changed = () => Object.keys(slots).some(k => slots[k] !== state.profile.slots[k]);
    function portrait(box, look) {
        const data = Object.fromEntries(Object.entries(look).map(([slot,id]) => [slot,items[id]?.asset]));
        starsArt.compose(box,{...data,effect_key:items[look.background]?.effect_key});
    }
    function update() {
        const profile = state.profile;
        items = Object.fromEntries(profile.items.map(i => [i.item_id,i]));
        if (!slots || Object.values(slots).some(id => !items[id]) || (saved && Object.keys(slots).every(k => saved[k] === slots[k]))) reset(false);
        saved = profile.slots;
        if (collection) collection = profile.collections.find(c => c.id === collection.id);
        set('lifetime','Зароблено за весь час · ' + profile.earned + ' ★');
        el('awards').replaceChildren();
        for (const a of profile.awards) {
            const box = add(el('awards'),'details');
            add(box,'summary',a.spin_id ? 'Приз Колеса · вручено' : 'Нова нагорода');
            add(box,'p',a.label);
            box.ontoggle = () => {
                if (box.open) submit('notices/' + a.id + '/seen',{},() => box.ontoggle = null);
            };
        }
    }
    function reset(draw = true) {
        slots = {...state.profile.slots};
        checked.clear();
        if (draw) render(page);
    }
    function tryOn(list) {
        if (state.busy) return;
        for (const item of list) {
            checked.delete(slots[item.slot]);
            slots[item.slot] = item.item_id;
            if (!item.owned) checked.add(item.item_id);
        }
        message('');
        render(page);
        el('look').scrollIntoView({block:'nearest'});
    }
    function select(key, set) {
        category = key;
        collection = set;
        render(page);
        el('tabs').scrollIntoView({block:'nearest'});
    }
    function render(next, entering = false) {
        const store = next === 'shop';
        if (entering || page !== next) {
            collection = null;
            category = store ? 'collections' : 'avatar';
        }
        page = next;
        const listing = store && !collection && category === 'collections';
        const simple = listing && !changed();
        const shown = Object.values(items).filter(i => store ? i.selling : i.owned);
        set('heading',store ? 'Магазин' : state.me.first_name || 'Мій профіль');
        el('look').hidden = simple;
        el('reset').hidden = !changed();
        el('catalog-title').hidden = store;
        portrait(el('look'),slots);
        const tabs = el('tabs'), route = el('route'), goods = el('goods');
        tabs.replaceChildren();
        route.replaceChildren();
        goods.replaceChildren();
        for (const [key,title] of Object.entries(store ? {collections:'Колекції',...labels} : labels)) {
            const b = button(tabs,'',() => select(key));
            active(b,category === key);
            if (key === category) add(b,'span','✓ ').setAttribute('aria-hidden','true');
            b.append(title);
        }
        goods.classList.toggle('collections',listing);
        if (listing) {
            add(route,'small','Відкрий колекцію або переглянь речі за типом.');
            for (const c of state.profile.collections) {
                const b = button(goods,'',() => select('collections',c));
                starsArt.cover(b,c.cover,c.name,count(c.count,['предмет','предмети','предметів']) + ' · від ' + c.min + ' ★');
            }
        } else {
            const list = shown.filter(i => collection ? i.collection_id === collection.id : category === i.slot);
            if (collection) {
                button(route,'‹ Усі колекції',() => select('collections'),'link');
                const row = add(route,'div','','row');
                add(row,'b',collection.name);
                const look = Object.keys(labels).map(slot => list.find(i => i.slot === slot && i.asset === collection.cover[slot])
                    || list.find(i => i.slot === slot)).filter(Boolean);
                button(row,'Приміряти образ',() => tryOn(look),'primary').disabled = look.length !== 3;
            }
            for (const i of list) {
                const b = button(goods,'',() => tryOn([i]),'item');
                starsArt.image(b,i.asset);
                add(b,'strong',i.name);
                active(b,slots[i.slot] === i.item_id);
                if (i.owned) add(b,'small',(state.profile.slots[i.slot] === i.item_id ? 'Встановлено' : 'У колекції') + ' · ' + i.collection);
                else {
                    if (i.percent_off) {
                        add(b,'s',i.base_price + ' ★');
                        add(b,'small','−' + i.percent_off + '% до ' + date(i.until) + ' за Києвом');
                    }
                    add(b,'strong',price(i),'gold');
                }
            }
        }
        if (!goods.childElementCount) add(goods,'p','Наразі немає доступних предметів.');
        cart();
    }
    function cart() {
        const box = el('cart');
        box.replaceChildren();
        const choices = selected().filter(i => !i.owned);
        el('save').disabled = choices.length > 0 || !changed();
        el('save').hidden = !changed() || choices.length > 0;
        if (!choices.length) return;
        add(box,'strong','Що купуємо?');
        for (const i of choices) {
            const line = add(box,'label');
            const check = add(line,'input');
            check.type = 'checkbox';
            check.checked = checked.has(i.item_id);
            check.onchange = () => {
                if (check.checked) checked.add(i.item_id); else checked.delete(i.item_id);
                total();
            };
            line.append(i.name + ' · ' + price(i));
        }
        const summary = add(box,'p');
        const pay = button(box,'Далі',checkout,'primary');
        pay.id = 'pay';
        function total() {
            const list = choices.filter(i => checked.has(i.item_id));
            const sum = list.reduce((s,i) => s + i.paid_price,0);
            const left = state.profile.balance - sum;
            summary.textContent = 'Разом ' + sum + ' ★ · ' + (left < 0 ? 'Бракує ' + -left : 'Залишиться ' + left) + ' ★';
            pay.disabled = left < 0 || !sum;
            return {list,sum};
        }
        total();
        function checkout() {
            const {list,sum} = total();
            if (pay.disabled) return;
            const look = {...slots};
            for (const i of choices) if (!checked.has(i.item_id)) look[i.slot] = state.profile.slots[i.slot];
            const version = state.profile.version;
            const order = {items:list.map(({item_id,quote}) => ({item_id,quote})),total:sum,balance:state.profile.balance};
            confirmAction('Підтвердити покупку?', box => {
                portrait(add(box,'div'),look);
                for (const i of list) add(box,'p',i.name + ' · ' + price(i));
                add(box,'strong',summary.textContent);
            },'Купити за ' + sum + ' ★',key => submit('shop',order,async () => {
                checked.clear();
                slots = look;
                await load();
                message('Придбано за ' + sum + ' ★. Речі вже у твоїй колекції.');
                confirmAction('Покупка успішна',box => {
                    portrait(add(box,'div'),look);
                    add(box,'p','Однокласники побачать новий вигляд після збереження.');
                },'Зберегти вигляд',key => save(look,version,key),'Пізніше');
            },key));
        }
    }
    function save(look, version, key) {
        return submit('profile',{...look,version},async () => {
            slots = null;
            await load();
            message('Вигляд збережено.');
        },key);
    }
    el('save').onclick = () => save(slots,state.profile.version);
    el('reset').onclick = () => reset();
    return {update,render,portrait,back:() => {
        if (!collection) return false;
        select('collections');
        return true;
    }};
}
