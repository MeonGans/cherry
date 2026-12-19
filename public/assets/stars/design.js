(() => {
    const el = id => document.getElementById(id);
    const {sets, items} = window.starsCatalog;
    const {image,create,compose,cover} = starsArt;
    const form = el('appearanceEditor');
    const find = id => items.find(i => i.id === Number(id));
    const setOf = id => sets.find(s => s.id === Number(id));
    const available = (slot,set) => items.find(i => i.slot === slot && i.is_active && i.asset && (!set || i.collection_id === set.id));
    const pick = (slot,set) => (available(slot,set) || available(slot))?.asset;
    const sample = () => ({avatar:pick('avatar'),frame:pick('frame'),background:pick('background')});
    const imageUrls = new WeakMap();
    function file(input, original) {
        const blob = input.files[0];
        const prev = imageUrls.get(input);
        if (prev?.blob === blob) return prev?.url || original;
        if (prev) URL.revokeObjectURL(prev.url);
        if (!blob) { imageUrls.delete(input); return original; }
        const url = URL.createObjectURL(blob);
        imageUrls.set(input,{blob,url});
        return url;
    }

    document.querySelectorAll('.design-form').forEach(f => {
        f.querySelector('.cancel').onclick = () => location.reload();
        f.onsubmit = async e => {
            e.preventDefault();
            const data = new FormData(f);
            if (f.dataset.saving) return;
            if (e.submitter?.name === 'restore') data.set('restore','1');
            else if (f === form && el('publish').hidden) { el('review').click(); return; }
            const text = data.has('restore') ? 'Повернути попереднє оформлення класу?' :
                f === form ? el('publish').textContent + '?' : 'Зберегти зміни для класу?' +
                    (f === el('itemEditor') ? ' ' + el('owners').textContent : '');
            if (!confirm(text)) return;
            const error = f.querySelector('[role=alert]');
            error.textContent = '';
            f.dataset.saving = '1';
            try {
                const res = await fetch(f.action,{method:'POST',headers:{Accept:'application/json'},body:data,redirect:'error'});
                const result = await res.json();
                if (!res.ok) { error.textContent = result.message; return; }
                if (result.id) location.hash = (f === el('itemEditor') ? 'item-' : 'collection-') + result.id;
                location.reload();
            } catch { error.textContent = 'Перевірте з’єднання, розмір файлу й повторіть спробу.'; }
            finally { delete f.dataset.saving; }
        };
    });
    if (form) {
        let screen = 'home';
        const p = el('sample'), f = form.elements;
        function preview() {
            p.replaceChildren();
            p.dataset.theme = f.theme_key.value;
            create(p,'h2','',{home:'✦ Stars',account:'Мій профіль',shop:'Магазин'}[screen]);
            if (screen === 'shop') {
                for (const set of sets.filter(s => s.is_active && ['permanent','seasonal'].includes(s.kind))) {
                    const sale = items.filter(i => i.collection_id === set.id && i.is_active && i.channel === 'shop');
                    if (sale.length) cover(create(p,'div'),set.cover,set.name,'Предметів · ' + sale.length);
                }
                return;
            }
            if (screen === 'home' && f.welcome_enabled.value === '1') {
                const banner = create(p,'div','welcome');
                image(banner,file(f.artwork,f.remove.checked ? '' : f.artwork.dataset.current));
                create(banner,'strong','',f.welcome_title.value.replaceAll('{name}','Ім’я') || 'Привіт!');
                create(banner,'p','',f.welcome_text.value.replaceAll('{name}','Ім’я'));
            }
            compose(create(p,'div'),sample());
            const card = create(p,'div','card row');
            create(card,'strong','',screen === 'home' ? 'Світлячки' : 'Мій образ');
            const b = create(card,'button','primary',screen === 'home' ? 'Грати' : 'Зберегти вигляд');
            b.disabled = true;
        }
        form.oninput = () => { el('publish').hidden = true; preview(); };
        el('review').onclick = () => {
            if (!form.reportValidity()) return;
            preview();
            el('publish').hidden = false;
            p.scrollIntoView({block:'nearest'});
        };
        el('screens').onclick = e => {
            if (!e.target.dataset.screen) return;
            screen = e.target.dataset.screen;
            preview();
        };
        preview();
        return;
    }

    const rows = el('catalogRows'), item = el('itemEditor'), collection = el('collectionEditor');
    let mode, current;
    const option = (field, key) => Array.from(field.options).find(o => o.value === key)?.text || key;
    function listing() {
        rows.replaceChildren();
        const isItem = mode === 'item';
        const match = (id, value) => !el(id).value || el(id).value === String(value);
        const query = el('find').value.toLocaleLowerCase('uk').trim();
        for (const row of isItem ? items : sets) {
            if (!(row.name + ' ' + (row.sku || row.code)).toLocaleLowerCase('uk').includes(query)
                || !match('bySet',isItem ? row.collection_id : row.id) || !match('byState',row.is_active)) continue;
            if (isItem && (!match('byChannel',row.channel) || !match('bySlot',row.slot))) continue;
            const b = create(rows,'button');
            b.setAttribute('aria-pressed',String(row.id === current?.id));
            image(b,isItem ? row.asset : row.cover.background || row.cover.avatar);
            const info = create(b,'span');
            create(info,'b','',row.name);
            create(info,'small','',isItem ? row.sku + ' · ' + setOf(row.collection_id).name : row.code + ' · ' + option(collection.elements.kind,row.kind));
            create(info,'small','',isItem ? [option(el('bySlot'),row.slot),option(el('byChannel'),row.channel),
                row.base_price == null ? '' : row.base_price + ' ★'].filter(Boolean).join(' · ') :
                'Активних ' + row.count + (row.kind === 'wheel' ? ' · Скриня ' + row.ready + '/3' : '') +
                (row.starts_at || row.ends_at ? ' · ' + (row.starts_at || '…') + ' — ' + (row.ends_at || '…') : ''));
            create(info,'small','',row.is_active ? 'Опубліковано' : 'Приховано');
            b.onclick = () => edit(row);
        }
        if (!rows.childElementCount) rows.textContent = 'Збігів немає.';
    }
    function tab(next) {
        mode = next;
        current = null;
        el('sets').classList.toggle('btn-primary',mode === 'collection');
        el('items').classList.toggle('btn-primary',mode === 'item');
        item.hidden = collection.hidden = true;
        el('placeholder').hidden = false;
        el('byChannel').hidden = el('bySlot').hidden = mode !== 'item';
        listing();
    }
    function previewCollection() {
        const f = collection.elements;
        const layers = {};
        for (const slot of ['avatar','background']) {
            const selected = find(f['cover_' + slot + '_item_id'].value);
            layers[slot] = selected?.asset || (current && available(slot,current)?.asset);
        }
        cover(el('coverPreview'),layers,f.name.value || 'Назва колекції','Активних предметів · ' + (current?.count || 0));
        el('coverWarning').textContent = current?.warning || (current && (!layers.avatar || !layers.background))
            ? 'Бракує шару картки. Виберіть активний фон і героя цієї колекції.' : '';
        el('chest').hidden = f.kind.value !== 'wheel';
        el('chest').querySelector('b').textContent = 'Готовність скрині · ' + (current?.ready || 0) + '/3';
    }
    function previewItem() {
        const f = item.elements, slot = f.slot.value;
        const previous = f.restore_graphic.checked && current?.previous;
        f.restore_graphic.parentElement.hidden = !current?.previous;
        f.artwork.disabled = !!previous;
        const src = previous ? '/' + previous.asset_path : file(f.artwork,current?.asset);
        el('checker').hidden = !src;
        if (src) el('checker').src = src;
        el('fileLabel').textContent = (current?.asset ? 'Замінити' : 'Завантажити') + (slot === 'background'
            ? ' · 1600 × 800, PNG до 8 МіБ або WebP до 1 МіБ' : ' · PNG RGBA 512 × 512 до 1 МіБ');
        f.base_price.disabled = f.channel.value !== 'shop';
        f.base_price.parentElement.hidden = f.base_price.disabled;
        f.effect_key.parentElement.hidden = slot !== 'background';
        const look = {...sample(),[slot]:src,effect_key:previous ? previous.effect_key : slot === 'background' ? f.effect_key.value : 'none'};
        const reference = sku => items.find(i => i.sku === sku)?.asset;
        if (slot === 'avatar') look.frame = reference('orbit/frame/0');
        compose(el('tryFirst'),look);
        el('trySecond').hidden = slot !== 'avatar';
        if (slot === 'avatar') compose(el('trySecond'),{...look,frame:reference('forest/frame/0')});
    }
    function edit(row) {
        current = row;
        const f = mode === 'item' ? item : collection;
        f.hidden = false;
        el('placeholder').hidden = true;
        f.reset();
        // Hidden inputs keep their programmatic value across form.reset().
        f.elements.namedItem('id').value = '';
        f.elements.design_version.value = 0;
        if (f === item) f.elements.price_version.value = 0;
        f.elements.action_key.value = crypto.randomUUID();
        f.querySelector('[role=alert]').textContent = '';
        f.querySelector('.code').textContent = row?.code || row?.sku || 'Новий запис';
        f.querySelector('.hide').hidden = !row?.is_active;
        f.querySelector('.hide').onclick = () => { f.elements.is_active.value = '0'; f.requestSubmit(); };
        if (f === collection) {
            for (const slot of ['avatar','background']) {
                const menu = f.elements['cover_' + slot + '_item_id'];
                menu.replaceChildren(new Option('Автоматично',''));
                for (const i of items.filter(i => i.collection_id === row?.id && i.slot === slot && i.is_active && i.asset))
                    menu.add(new Option(i.name,i.id));
            }
        }
        if (row) for (const [key,value] of Object.entries(row)) {
            const field = f.elements.namedItem(key);
            if (field) field.value = value ?? '';
        }
        if (f === item) {
            const fields = item.elements;
            el('owners').textContent = 'Власників · ' + (row?.owners || 0);
            fields.slot.parentElement.hidden = fields.channel.parentElement.hidden = !!row;
            if (!row) {
                fields.collection_id.value = el('bySet').value || sets.find(s => s.kind === 'permanent')?.id || sets[0]?.id;
                defaultPrice();
            }
            previewItem();
        } else previewCollection();
        listing();
        if (matchMedia('(max-width:900px)').matches) f.scrollIntoView({block:'start'});
    }
    function defaultPrice() {
        if (current) return;
        const f = item.elements;
        const kind = setOf(f.collection_id.value)?.kind;
        f.channel.value = ['permanent','seasonal'].includes(kind) ? 'shop' : kind;
        f.base_price.value = {avatar:20,frame:15,background:25}[f.slot.value];
    }
    item.oninput = e => {
        if (['slot','collection_id'].includes(e.target.name)) defaultPrice();
        previewItem();
    };
    collection.oninput = previewCollection;
    el('filters').oninput = listing;
    el('sets').onclick = () => tab('collection');
    el('items').onclick = () => tab('item');
    el('create').onclick = () => edit(null);
    const match = location.hash.match(/^#(item|collection)-(\d+)$/);
    tab(match?.[1] || 'collection');
    if (match) edit((mode === 'item' ? find : setOf)(match[2]));
})();
