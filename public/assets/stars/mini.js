function starsMini({el,api,add,load,failed}) {
    const params = new URLSearchParams(location.search);
    let page = params.has('spin_id') || params.has('transaction_id') || params.get('tab')==='tickets'
        ? 'wallet' : params.get('tab')==='games' ? 'games' : 'account';
    let profile, items, slots, category, busy=false, game, turns, audio, generation=0;
    const labels = {avatar:'Аватари',frame:'Рамки',background:'Фони'};
    const checked = new Set();
    const message = text => el('feedback').textContent=text;
    const price = i => (i.percent_off ? i.base_price+' ⭐ −'+i.percent_off+'% → ' : '')+i.paid_price+' ⭐';
    const date = stamp => new Date(stamp).toLocaleString('uk-UA',{timeZone:'Europe/Kiev'});
    function image(container,item) {
        const img=add(container,'img','');
        img.alt=item.name;
        img.src=item.asset;
    }
    async function submit(path,body,done) {
        if (busy) return;
        busy=true;
        const key=crypto.randomUUID();
        try {
            let result;
            try { result=await api(path,body,key); }
            catch (error) {
                if (error.status || error.drawing) throw error;
                result=await api(path,body,key);
            }
            await done(result);
        } catch(error) {
            if (!error.drawing && [409,422].includes(error.status)) {
                stop();
                slots=null;
                checked.clear();
                message('Вибір або дані змінилися. Перевір оновлені ціни, баланс і придбані речі.');
                await load().catch(failed);
            } else failed(error);
        } finally { busy=false; }
    }
    function open(next) {
        if (game && next!=='games') {
            if (!confirm('Вийти з гри без запису результату?')) return;
            return leave(()=>open(next));
        }
        if (next!==page) {
            category=null;
            message('');
        }
        page=next;
        document.querySelectorAll('[data-page]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.page===page)));
        el('wallet').hidden=page!=='wallet';
        el('games').hidden=page!=='games';
        el('wardrobe').hidden=!['shop','account'].includes(page);
        el('personal').hidden=page!=='account';
        if (!el('wardrobe').hidden) render();
    }
    document.querySelectorAll('[data-page]').forEach(b=>b.onclick=()=>{ if (!busy) open(b.dataset.page); });
    function render() {
        const store=page==='shop';
        const shown=Object.values(items).filter(i=>store?i.selling:i.owned);
        el('catalog-title').textContent=store?'Магазин · примірка':'Змінити вигляд';
        el('look').replaceChildren();
        for (const slot of ['background','avatar','frame']) image(el('look'),items[slots[slot]]);
        category ||= store?'collections':'avatar';
        el('tabs').replaceChildren();
        const tabs=store?{collections:'Колекції',...labels}:labels;
        const goods=el('goods');
        goods.replaceChildren();
        const select = key => { category=key; render(); goods.scrollTop=0; };
        for (const [key,title] of Object.entries(tabs)) {
            const button=add(el('tabs'),'button',title);
            button.setAttribute('aria-pressed',String(category===key));
            button.onclick=()=>select(key);
        }
        if (category==='collections') {
            for (const name of new Set(shown.map(i=>i.collection))) {
                const set=shown.filter(i=>i.collection===name);
                const button=add(goods,'button','');
                image(button,set.find(i=>i.slot==='background')||set[0]);
                add(button,'strong',name);
                add(button,'small',set.length+' предметів');
                button.onclick=()=>select(name);
            }
        } else for (const i of shown.filter(i=>category===i.collection||category===i.slot)) {
            const button=add(goods,'button','');
            image(button,i);
            add(button,'strong',i.name);
            button.setAttribute('aria-pressed',String(slots[i.slot]===i.item_id));
            if (i.owned) {
                add(button,'small',(profile.slots[i.slot]===i.item_id?'Встановлено':'У колекції')+' · '+i.collection);
            } else {
                if (i.percent_off) {
                    add(button,'s',i.base_price+' ⭐');
                    add(button,'small','−'+i.percent_off+'% до '+date(i.until)+' за Києвом');
                }
                add(button,'strong',i.paid_price+' ⭐');
            }
            button.onclick=()=>{
                if (busy) return;
                checked.delete(slots[i.slot]);
                slots[i.slot]=i.item_id;
                message('');
                render();
            };
        }
        cart();
    }
    function cart() {
        const box=el('cart');
        box.replaceChildren();
        const choices=Object.values(slots).map(id=>items[id]).filter(i=>!i.owned);
        el('save').disabled=choices.length>0 || !Object.keys(slots).some(k=>slots[k]!==profile.slots[k]);
        if (!choices.length) return;
        add(box,'strong','Що купуємо?');
        for (const i of choices) {
            const line=add(box,'label','');
            const check=add(line,'input','');
            check.type='checkbox';
            check.checked=checked.has(i.item_id);
            check.onchange=()=>{
                if (check.checked) checked.add(i.item_id); else checked.delete(i.item_id);
                cart();
            };
            line.append(' '+i.name+' · '+price(i));
        }
        const selected=choices.filter(i=>checked.has(i.item_id));
        const total=selected.reduce((s,i)=>s+i.paid_price,0);
        const remaining=profile.balance-total;
        const summary=remaining<0?'Бракує '+(-remaining)+' ⭐':'Баланс '+profile.balance+' ⭐ · залишиться '+remaining+' ⭐';
        add(box,'p',summary);
        const pay=add(box,'button','Купити за '+total+' ⭐');
        pay.id='pay';
        pay.disabled=remaining<0 || !total;
        pay.onclick=()=>{
            if (!confirm('Підтвердити покупку?\n'+selected.map(i=>i.name+' · '+price(i)).join('\n')+'\nРазом '+total+' ⭐\n'+summary)) return;
            submit('shop',{items:selected.map(({item_id,quote})=>({item_id,quote})),total,balance:profile.balance},async()=>{
                for (const i of choices) if (!checked.has(i.item_id)) slots[i.slot]=profile.slots[i.slot];
                checked.clear();
                await load();
                message('Придбано за '+total+' ⭐. Натисни «Зберегти вигляд», щоб встановити речі.');
            });
        };
        add(box,'button','Залишити лише свої речі').onclick=()=>{
            for (const i of choices) slots[i.slot]=profile.slots[i.slot];
            checked.clear();
            render();
        };
    }
    el('reset').onclick=()=>{ slots={...profile.slots}; checked.clear(); render(); };
    el('save').onclick=()=>submit('profile',{...slots,version:profile.version},async()=>{
        slots=null;
        await load();
        message('Вигляд збережено.');
    });
    el('preferences').onclick=()=>submit('notifications',{
        notify_awards:el('notify_awards').checked,notify_tickets:el('notify_tickets').checked
    },()=>message('Налаштування збережено.'));

    const glade=el('glade');
    const dots=Array.from({length:9},(_,i)=>{
        const b=add(glade,'button','');
        b.setAttribute('aria-label','Світлячок '+(i+1));
        b.onclick=()=>tap(i+1);
        return b;
    });
    const lock=value=>dots.forEach(b=>b.disabled=value);
    const signal=text=>el('signal').textContent=text;
    const wait=ms=>new Promise(resolve=>setTimeout(resolve,ms));
    function flash(n) {
        const dot=dots[n-1];
        dot.classList.add('lit');
        setTimeout(()=>dot.classList.remove('lit'),350);
        if (audio && el('sound').checked) {
            const note=audio.createOscillator(), volume=audio.createGain();
            note.frequency.value=320+n*38;
            volume.gain.value=.06;
            volume.gain.exponentialRampToValueAtTime(.001,audio.currentTime+.28);
            note.connect(volume).connect(audio.destination);
            note.start();
            note.stop(audio.currentTime+.3);
        }
    }
    el('sound').onchange=()=>{
        if (el('sound').checked && window.AudioContext) audio ||= new AudioContext();
    };
    function stop() {
        generation++;
        lock(true);
        game=null;
        glade.hidden=el('exit').hidden=true;
        el('play').hidden=false;
        el('play').textContent='Зіграти ще';
    }
    function leave(done) {
        if (!game || busy) return;
        generation++;
        const {level,version}=game;
        submit('fireflies/'+game.game+'/exit',{level,version},()=>{
            stop();
            signal('Спробу завершено без запису рекорду.');
            done?.();
        });
    }
    async function show(next) {
        game=next;
        const turn=++generation;
        turns=[];
        lock(true);
        dots.forEach(d=>d.classList.remove('wrong','lit'));
        glade.hidden=el('exit').hidden=false;
        el('play').hidden=true;
        signal('Рівень '+game.level+' · Запам’ятай');
        await wait(650);
        for (const n of next.sequence) {
            if (generation!==turn) return;
            flash(n);
            await wait(620);
        }
        if (generation!==turn) return;
        signal('Твоя черга · '+next.sequence.length+' спалахів');
        lock(false);
    }
    function tap(n) {
        if (busy || !game) return;
        flash(n);
        turns.push(n);
        const {level,version,sequence}=game;
        if (sequence[turns.length-1]===n && turns.length<sequence.length) return;
        lock(true);
        submit('fireflies/'+game.game+'/answer',{level,version,positions:turns},async result=>{
            if (result.status==='completed') {
                stop();
                glade.hidden=false;
                dots[n-1].classList.add('wrong');
                dots[result.expected-1].classList.add('lit');
                signal('Помилка на кроці '+result.mistake+'. Потрібен №'+result.expected+'. Результат — '+result.score+'. '+(result.improved?'Новий рекорд':'Рекорд')+' — '+result.record+'.');
                await refresh();
            } else {
                if (result.points) {
                    await load();
                    message('Зірка тижня · +'+result.points+' ⭐');
                }
                show(result);
            }
        });
    }
    el('play').onclick=()=>submit('fireflies',{},result=>{message('');show(result);});
    el('exit').onclick=()=>leave();
    async function refresh() {
        profile=await api('profile');
        items=Object.fromEntries(profile.items.map(i=>[i.item_id,i]));
        if (!slots || Object.values(slots).some(id=>!items[id])) slots={...profile.slots};
        el('lifetime').textContent='Зароблено за весь час · '+profile.earned+' ⭐';
        for (const [key,value] of Object.entries(profile.notifications)) el(key).checked=value;
        el('awards').replaceChildren();
        for (const a of profile.awards) {
            const box=add(el('awards'),'details','');
            add(box,'summary',a.spin_id?'Приз Колеса · вручено':'Нова нагорода');
            add(box,'p',a.label);
            box.ontoggle=()=>{
                if (box.open) submit('notices/'+a.id+'/seen',{},()=>{box.ontoggle=null;});
            };
        }
        const g=profile.game;
        el('play').disabled=g.mode==='paused';
        el('limit').textContent='Рекорд — '+g.record+' · '+(g.mode==='paused'?'Гру призупинено':
            g.mode==='practice'?'Тиждень тренувань без зірок':g.earned?'Отримано '+g.earned+' ⭐ · грай для рекорду':
            'Повтори 7 спалахів на рівні 5 та отримай '+g.limit+' ⭐ раз на тиждень');
        open(page);
    }
    return {refresh,stop};
}
