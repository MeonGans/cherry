function starsFireflies({el,add,set,state,submit,load,message}) {
    let game, generation = 0, turns, audio, completed = 0;
    const glade = el('glade');
    const dots = Array.from({length:9},(_,i) => {
        const b = add(glade,'button','');
        starsArt.image(b,'/assets/stars/ui/game_fireflies.png');
        add(b,'span',i + 1);
        b.setAttribute('aria-label','Світлячок ' + (i+1));
        b.onclick = () => tap(i+1);
        return b;
    });
    const lock = value => dots.forEach(b => b.disabled = value);
    const flashMs = 350, stepMs = 620;
    // Pause only the sequence display while the student reads the earning rules.
    let pauseStep;
    function wait(ms) {
        const turn = generation;
        return new Promise(resolve => {
            function resume() {
                const started = performance.now();
                const timer = setTimeout(() => {
                    if (turn === generation) pauseStep = null;
                    resolve();
                },ms);
                pauseStep = dialog => {
                    clearTimeout(timer);
                    ms = Math.max(0,ms - (performance.now() - started));
                    dialog.addEventListener('close',() => {
                        if (turn === generation) resume(); else resolve();
                    },{once:true});
                };
            }
            resume();
        });
    }
    const levels = length => Math.max(0,length - 2);
    const record = length => levels(length) ? levels(length) + ' рівень' : 'Ще немає';
    function goal() {
        const g = state.profile.game;
        return g.mode === 'paused' ? 'Гру призупинено' : g.mode === 'practice' ? 'Тренування без зірок' :
            g.earned ? 'Виконано ✓ · +' + g.earned + ' ★' : '5 рівнів · +' + g.limit + ' ★';
    }
    function update() {
        const g = state.profile.game;
        set('record',record(g.record));
        set('goal',g.mode === 'active' ? g.earned ? 'Виконано ✓' : 'Пройти 5 рівнів' : 'Без нагороди');
        set('prize',g.mode === 'active' && !g.earned ? '+' + g.limit + ' ★' : goal());
        el('play').disabled = g.mode === 'paused';
        const track = el('track');
        track.replaceChildren();
        const n = g.earned ? 5 : Math.min(completed,5);
        track.setAttribute('aria-label','Пройдено ' + n + ' з 5');
        for (let i = 0; i < 5; i++) add(track,'i','',i < n ? 'filled' : '');
    }
    function library() {
        el('library').hidden = false;
        el('field').hidden = true;
    }
    function startScreen() {
        el('library').hidden = true;
        el('field').hidden = false;
        el('intro').hidden = false;
        set('stage','');
        set('signal','');
        glade.hidden = true;
        set('play','Грати');
        completed = 0;
        update();
    }
    function flash(n, preview = false) {
        const dot = dots[n-1];
        dot.classList.add('lit');
        clearTimeout(dot.timer);
        if (!preview) dot.timer = setTimeout(() => dot.classList.remove('lit'),flashMs);
        if (audio && state.sound) {
            try {
                const note = audio.createOscillator(), volume = audio.createGain();
                note.frequency.value = 320 + n*38;
                volume.gain.value = .06;
                volume.gain.exponentialRampToValueAtTime(.001,audio.currentTime+.28);
                note.connect(volume).connect(audio.destination);
                note.start();
                note.stop(audio.currentTime+.3);
            } catch { audio = null; }
        }
    }
    function clearLights() {
        dots.forEach(d => {
            clearTimeout(d.timer);
            d.classList.remove('wrong','lit');
        });
    }
    function stop(showResult = false) {
        generation++;
        pauseStep = null;
        lock(true);
        clearLights();
        game = null;
        glade.hidden = !showResult;
        el('intro').hidden = showResult;
        el('exit').hidden = true;
        el('play').hidden = el('classLink').hidden = el('backGames').hidden = false;
        set('play','Зіграти ще');
    }
    function leave(done = library) {
        if (!game) return done();
        if (state.busy || !confirm('Вийти з гри без запису результату?')) return;
        generation++;
        const {level,version} = game;
        submit('fireflies/' + game.game + '/exit',{level,version},() => {
            stop();
            done();
        });
    }
    async function show(next) {
        game = next;
        const turn = ++generation;
        turns = [];
        completed = game.level - 1;
        update();
        lock(true);
        clearLights();
        glade.hidden = el('exit').hidden = false;
        el('intro').hidden = el('play').hidden = el('classLink').hidden = el('backGames').hidden = true;
        set('stage','Рівень ' + game.level);
        set('signal','Запам’ятай');
        await wait(650);
        for (const n of next.sequence) {
            if (generation !== turn) return;
            flash(n,true);
            await wait(flashMs);
            if (generation !== turn) return;
            dots[n-1].classList.remove('lit');
            await wait(stepMs - flashMs);
        }
        if (generation !== turn) return;
        set('signal','Твоя черга');
        lock(false);
    }
    function tap(n) {
        if (state.busy || !game) return;
        flash(n);
        turns.push(n);
        const {level,version,sequence} = game;
        if (sequence[turns.length-1] === n && turns.length < sequence.length) return;
        lock(true);
        submit('fireflies/' + game.game + '/answer',{level,version,positions:turns},async result => {
            if (result.status === 'completed') {
                stop(true);
                dots[n-1].classList.add('wrong');
                dots[result.expected-1].classList.add('lit');
                completed = levels(result.score);
                set('stage','Пройдено рівнів · ' + completed);
                set('signal','Крок ' + result.mistake + ' · потрібен №' + result.expected +
                    (result.improved ? ' · Новий рекорд!' : ''));
                await load();
            } else {
                if (result.points) {
                    await load();
                    message('Виконано ✓ · +' + result.points + ' ★. Далі грай заради рекорду.');
                }
                show(result);
            }
        });
    }
    el('game-fireflies').onclick = startScreen;
    el('backGames').onclick = library;
    el('play').onclick = () => {
        if (state.sound) {
            try {
                audio ||= new (window.AudioContext || window.webkitAudioContext)();
                audio.resume().catch(() => {});
            } catch { audio = null; }
        }
        submit('fireflies',{},result => { message(''); show(result); });
    };
    el('exit').onclick = () => leave();
    return {record,goal,update,library,startScreen,stop,leave,playing:() => !!game,
        pausePreview:dialog => pauseStep?.(dialog)};
}
