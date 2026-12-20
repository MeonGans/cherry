<!doctype html>
<html lang="uk" data-theme="night">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <title>Stars · Мій кабінет</title>
    @if(isset($localInitData) && app()->environment('local', 'testing') && PHP_SAPI === 'cli-server')
        <script>window.Telegram = {WebApp:{initData:@json($localInitData)}};</script>
    @else
        <script src="https://telegram.org/js/telegram-web-app.js"></script>
    @endif
    <link rel="stylesheet" href="/assets/stars/mini.css?v={{ \App\Services\Stars\Release::VERSION }}">
</head>
<body class="orbit" data-api="/{{ config('stars.lab') ? 'stars-test' : 'stars' }}/mini/">
@if(config('stars.lab'))<strong class="lab-mark">TEST · Тестовий клас</strong>@endif
<p id="status" role="status">Перевіряємо вхід…</p>
<main hidden>
    <header>
        <b class="logo"><span>✦</span> Stars</b>
        <button id="classLink">Мій клас · <span id="title"></span></button>
        <button id="balance" type="button" aria-haspopup="dialog" aria-controls="earnings"></button>
        <button id="gear" aria-label="Налаштування">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m10 2-.8 2.5-2 .9-2.6-.9-2 3.6 1.9 2V14l-1.9 2 2 3.5 2.6-.9 2 .9L10 22h4l.8-2.5 2-.9 2.6.9 2-3.5-1.9-2v-3.9l1.9-2-2-3.6-2.6.9-2-.9L14 2z"/><circle cx="12" cy="12" r="3.6"/></svg>
        </button>
    </header>
    <p id="note"></p><p id="feedback" role="status"></p>
    <div id="home">
        <div id="greeting" class="row">
            <div><small id="subtitle">Мій профіль</small><h1 id="hello"></h1></div>
            <button data-page="account">Змінити образ</button>
        </div>
        <div id="welcome" hidden></div>
        <div class="look" id="portrait"></div>
        <div class="card" id="event" hidden>
            <div class="row"><b>Колесо фортуни</b><small id="when"></small></div>
            <div class="pass row">
                <img class="ticket" src="/assets/stars/ui/ticket_gold.png" alt="">
                <div><strong id="quantity"></strong><small id="deadline"></small></div>
                <button class="primary" id="goTickets">Квитки</button>
            </div>
            <div id="available"></div>
        </div>
        <div class="card" id="credit" hidden></div>
        <div id="combo" hidden></div>
        <div class="card row gameLink">
            <img src="/assets/stars/ui/game_fireflies.png" alt="">
            <div><b>Світлячки</b><small id="best"></small><small id="bonus"></small></div>
            <button id="goPlay">Грати</button>
        </div>
    </div>
    <div id="wardrobe" hidden>
        <div class="row"><h2 id="heading"></h2><button id="reset">Скинути примірку</button></div>
        <div id="look" class="look"></div>
        <div id="personal">
            <button id="preview">Як мене бачать</button>
            <p id="lifetime"></p><div id="awards"></div>
        </div>
        <div id="cart"></div>
        <button id="save" class="primary">Зберегти вигляд</button>
        <h2 id="catalog-title">Змінити вигляд</h2>
        <div id="tabs" class="tabs"></div>
        <div id="route"></div><div id="goods"></div>
    </div>
    <div id="games" hidden>
        <div id="library">
            <h2>Ігри</h2>
            @foreach(['fireflies'=>'Світлячки','minds'=>'Битва розумів','reefs'=>'Битва за рифи','courier'=>'Робот-кур’єр'] as $key=>$game)
                <button id="game-{{ $key }}" @disabled(!$loop->first)>
                    <img src="/assets/stars/ui/game_{{ $key }}.png" alt="">
                    <strong>{{ $game }}</strong><small>{{ $loop->first ? 'Грати →' : 'В розробці' }}</small>
                </button>
            @endforeach
        </div>
        <div id="field" hidden>
            <button id="backGames">‹ Усі ігри</button>
            <div id="intro">
                <img src="/assets/stars/ui/game_fireflies.png" alt="">
                <h2>Світлячки</h2><small>Запам’ятай порядок і повтори його</small>
            </div>
            <div id="stats">
                <div><small>Рекорд</small><strong id="record"></strong></div>
                <div><small>Ціль тижня</small><strong id="goal"></strong></div>
            </div>
            <div id="limit" class="row"><div id="track"></div><strong id="prize"></strong></div>
            <div id="stage"></div><div id="signal" aria-live="polite"></div>
            <div id="glade" hidden></div>
            <button id="play">Грати</button><button id="exit" hidden>Вийти</button>
        </div>
    </div>
    <div id="wallet" hidden>
        <h2>Квитки й історія</h2>
        <div class="tabs"><button id="myTickets">Мої квитки</button><button id="myHistory">Історія</button></div>
        <div id="tickets"></div>
        <div id="journal" hidden>
            <div class="row">
                <select id="semester" aria-label="Семестр"></select>
                <select id="filter" aria-label="Операції">
                    <option value="all">Усі</option><option value="plus">Нарахування</option><option value="adjust">Коригування</option>
                    <option value="shop">Покупки</option><option value="ticket">Квитки</option><option value="wheel_stars">Виграші</option><option value="firefly">Ігри</option>
                </select>
            </div>
            <div id="history"></div>
        </div>
        <button id="refresh">Оновити</button>
    </div>
    <nav aria-label="Мій кабінет">
        @foreach([
            'home'=>['Головна','M3 21V10l9-7 9 7v11h-6v-7H9v7z'],
            'account'=>['Профіль','M16 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0M4 21v-2a7 6 0 0 1 7-6h2a7 6 0 0 1 7 6v2'],
            'shop'=>['Магазин','M4 8h16l2 13H2zM8 10V6a4 4 0 0 1 8 0v4'],
            'games'=>['Ігри','M7 6h10q4 0 6 12-1 4-6-1H7q-5 5-6 1Q3 6 7 6M6 12h4M8 10v4M16 10h.3M18 13h.3'],
            'wallet'=>['Квитки','M2 5h20v5a2 2 0 0 0 0 4v5H2v-5a2 2 0 0 0 0-4zM15 6v2m0 3v2m0 3v2']
        ] as $page=>[$label,$icon])
            <button data-page="{{ $page }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $icon }}"/></svg>{{ $label }}</button>
        @endforeach
    </nav>
</main>
<dialog id="earnings" aria-labelledby="earningsTitle">
    <h2 id="earningsTitle">Як заробити зірки?</h2>
    <div class="earning-rules">
        <section>
            <h3>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 5q5-2 9 1 4-3 9-1v14q-5-2-9 1-4-3-9-1zM12 6v14"/></svg>
                Тематичні оцінки
            </h3>
            <dl class="grade-scale">
                @foreach(['1–3'=>1, '4–6'=>2, '7–8'=>3, '9'=>4, '10'=>6, '11'=>7, '12'=>10] as $mark=>$stars)
                    <div><dt>{{ $mark }}</dt><dd>{{ $stars }} ★</dd></div>
                @endforeach
            </dl>
        </section>
        <section>
            <h3>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m3 17 6-6 4 4 8-9m-7 0h7v7"/></svg>
                Особистий прогрес
            </h3>
            <p>Перша тематична з предмета за семестр — твій контрольний результат. Нова оцінка замінює його лише після бонусу.</p>
            <div class="progress-bonuses">
                <span>На 2–3 бали вище <b>+2 ★</b></span>
                <span>На 4 бали й більше <b>+4 ★</b></span>
            </div>
        </section>
        <section>
            <h3>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 3h10v6a5 5 0 0 1-10 0zM7 5H3v2q0 5 5 5m9-7h4v2q0 5-5 5m-4 2v6m-4 1h8"/></svg>
                Серія успіхів <b>+5 ★</b>
            </h3>
            <p>Три тематичні поспіль на 10–12 з одного предмета. Один бонус за семестр на всі предмети.</p>
        </section>
        <section>
            <h3>
                <img src="/assets/stars/ui/game_fireflies.png" alt="">
                Світлячки <b id="earningPoints"></b>
            </h3>
            <p>Пройди 5 рівнів за гру. Бонус раз на тиждень.</p>
            <p id="earningWeek"></p>
        </section>
    </div>
    <button type="button" class="primary" data-close>Зрозуміло</button>
</dialog>
<dialog id="settings" aria-labelledby="prefsTitle">
    <div class="row"><h2 id="prefsTitle">Налаштування</h2><button data-close aria-label="Закрити">×</button></div>
    <h3>Сповіщення</h3>
    <label><input id="notify_awards" type="checkbox"> Нарахування, виграші та коригування</label>
    <label><input id="notify_tickets" type="checkbox"> Нагадування про квитки</label>
    <h3>Звук і рух</h3>
    <label><input id="sound" type="checkbox"> Звук в іграх</label>
    <label><input id="motion" type="checkbox"> Анімація фону</label>
    <p id="settingsError" role="alert"></p>
    <div class="row"><button data-close>Скасувати</button><button class="primary" id="preferences">Зберегти</button></div>
</dialog>
<dialog id="classroom" aria-label="Мій клас">
    <div class="row"><h2 id="className"></h2><button data-close aria-label="Закрити">×</button></div>
    <div id="directory"><input id="searchName" aria-label="Пошук за іменем" placeholder="Пошук за іменем" type="search"><div id="classGrid"></div></div>
    <div id="guest" hidden><h2 id="guestName"></h2><div id="guestLook" class="look"></div><p id="guestStatus"></p><button id="toList">‹ До списку</button></div>
</dialog>
<dialog id="confirm" aria-label="Підтвердження"><div id="summary"></div><div class="row"><button id="back" data-close>Назад</button><button class="primary" id="approve"></button></div></dialog>
@foreach(['portrait','wardrobe','wallet','fireflies','mini'] as $script)
    <script src="/assets/stars/{{ $script }}.js?v={{ \App\Services\Stars\Release::VERSION }}"></script>
@endforeach
</body>
</html>
