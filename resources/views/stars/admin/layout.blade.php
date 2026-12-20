@php
    $lab = config('stars.lab');
    $pages = [
        'admin' => ['Головна', 'M3 3h7v7H3z M14 3h7v7h-7z M3 14h7v7H3z M14 14h7v7h-7z'],
        'students' => ['Учні', 'M15 21v-2a5 5 0 0 0-5-5H7a5 5 0 0 0-5 5v2 M12 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0 M16 4a4 4 0 0 1 0 7 M18 15q4 1 4 6'],
        'learning' => ['Навчання', 'M12 6Q7 3 2 5v14q5-2 10 1 5-3 10-1V5q-5-2-10 1v14'],
        'ledger' => ['Зірки', 'M12 2l3 6.5 7 1-5 5 1 7-6-3.5-6 3.5 1-7-5-5 7-1z'],
        'shop' => ['Магазин', 'M5 7h14l2 14H3z M8 10V6a4 4 0 0 1 8 0v4'],
        'wheel' => ['Колесо фортуни', 'M22 12a10 10 0 1 1-20 0 10 10 0 1 1 20 0 M12 2v20 M2 12h20 M5 5l14 14 M5 19L19 5'],
        'games' => ['Мініігри', 'M7 6h10q4 0 5 11-1 4-5-1l-1-1H8l-1 1q-4 5-5 1Q3 6 7 6 M6 11h4 M8 9v4 M15 12h.2 M18 10h.2'],
        'settings' => ['Налаштування', 'M3 7h3m5 0h10 M3 17h10m5 0h3 M11 7a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0 M18 17a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0'],
    ];
    $tools = [];
    if ($lab) {
        $tools = ['' => 'Тестовий клас'];
        if ($class->activeStudents()->exists()) {
            $tools += [
                '#snapshots' => 'Збереження класу',
                '#notifications' => 'Баланс і сповіщення',
                '#wheel' => 'Квитки й розіграш',
                '#fireflies' => 'Світлячки',
                '#clock' => 'Час стенда',
                '#events' => 'Журнал подій',
            ];
        }
        $testEvent = $class->rows('wheel_events')->orderByRaw("CASE WHEN status = 'live' THEN 0 ELSE 1 END")->latest('id')->value('id');
    }
    $active = match(request()->route()->getName()) {
        'stars.products' => $lab ? 'products' : 'wheel',
        'stars.rehearsal' => $lab ? 'rehearsal' : 'wheel',
        'stars.token', 'stars.appearance' => 'settings',
        default => Illuminate\Support\Str::after(request()->route()->getName(), 'stars.'),
    };
    $title = match(request()->route()->getName()) {
        'stars.products' => 'Фізичні товари',
        'stars.rehearsal' => 'Репетиція колеса',
        'stars.appearance' => 'Оформлення',
        'stars.lab' => 'Тестовий клас',
        'stars.lab.messages' => 'Приклади сповіщень',
        default => $pages[$active][0],
    };
    // Switch installations without carrying event IDs, filters or form data across.
    $section = match (request()->route()->getName()) {
        'stars.admin', 'stars.lab', 'stars.lab.messages' => $lab ? '' : '/lab',
        'stars.rehearsal' => '/wheel',
        'stars.products' => '/wheel/products',
        'stars.appearance' => '/settings/appearance',
        default => '/'.$active,
    };
@endphp
<!doctype html>
<html lang="uk" @if($lab) data-stars-lab @endif>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $lab ? 'TEST · ' : '' }}{{ $title }} · Stars 2.0</title>
    <link rel="stylesheet" href="{{ asset('assets/stars/admin.css') }}?v={{ \App\Services\Stars\Release::VERSION }}">
    @if(isset($design))
        <link rel="stylesheet" href="/assets/stars/mini.css?v={{ \App\Services\Stars\Release::VERSION }}">
        <link rel="stylesheet" href="/assets/stars/design.css?v={{ \App\Services\Stars\Release::VERSION }}">
        <script src="/assets/stars/portrait.js?v={{ \App\Services\Stars\Release::VERSION }}" defer></script>
        <script src="/assets/stars/design.js?v={{ \App\Services\Stars\Release::VERSION }}" defer></script>
    @endif
</head>
<body>
<a class="skip" href="#workspace">До вмісту</a>
<aside id="sidebar">
    <a class="brand" href="{{ route('stars.admin') }}">
        <svg viewBox="0 0 32 32" aria-hidden="true"><path fill="#ffcf67" d="M14 1Q16 15 28 17 16 19 14 32 12 19 0 17 12 15 14 1"/><path fill="#bfafff" d="m26 0 1.6 4.4L32 6l-4.4 1.6L26 12l-1.6-4.4L20 6l4.4-1.6Z"/></svg>
        Stars <small>{{ $lab ? 'TEST' : '2.0' }}</small>
    </a>
    @if($lab || config('stars_lab.enabled'))
        <a class="switch-mode" href="{{ $lab ? '/stars/admin' : '/stars-test/admin' }}{{ $section }}">
            <span aria-hidden="true">⇄</span> {{ $lab ? 'У робочий режим' : 'У тестовий режим' }}
        </a>
    @endif
    <nav aria-label="Розділи Stars">
        @foreach($pages as $page => [$label, $icon])
            <a href="{{ route('stars.'.$page) }}" @if($active === $page) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="{{ $icon }}"/></svg>{{ $label }}
            </a>
        @endforeach
    </nav>
    @if($lab)
        <nav class="test-tools" aria-label="Тестові інструменти">
            <strong>Тестові інструменти</strong>
            <a href="{{ route('stars.lab.messages') }}" @if($active === 'lab.messages') aria-current="page" @endif>Приклади сповіщень</a>
            @foreach($tools as $hash => $label)
                <a href="{{ route('stars.lab') }}{{ $hash }}" data-section="{{ $hash }}"
                   @if($active === 'lab' && !$hash) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
            <a href="{{ route('stars.products') }}" @if($active === 'products') aria-current="page" @endif>Фізичні товари</a>
            @if($testEvent)
                <a href="{{ route('stars.rehearsal', $testEvent) }}" @if($active === 'rehearsal') aria-current="page" @endif>Репетиція колеса</a>
            @endif
        </nav>
    @else
        <a class="back" href="{{ route('admin.dashboard') }}">← &nbsp; До CherryCamp</a>
    @endif
    <small class="px-3 py-2 text-center">{{ \App\Services\Stars\Release::LABEL }}</small>
</aside>
<div id="shade" hidden></div>
<header>
    <button id="menu" aria-controls="sidebar" aria-expanded="false" aria-label="Меню">☰</button>
    <h1>@if($lab)<span class="test-mark">TEST</span> @endif{{ $title }}</h1>
    <span class="badge">{{ $class->name }}</span>
    <form method="post" action="{{ route('admin.logout') }}">@csrf<button class="btn btn-sm">Вийти</button></form>
</header>
<main id="workspace" class="space-y-5">
    @if(session('success'))<div class="panel text-success" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="panel text-danger" role="alert">{{ $errors->first() }}</div>@endif
    @yield('content')
</main>
<dialog class="panel" id="confirmation" aria-labelledby="confirm-title" aria-describedby="confirm-message">
    <form method="dialog" class="space-y-3">
        <h2 id="confirm-title">Підтвердьте дію</h2>
        <p id="confirm-message"></p>
        <div class="flex gap-2">
            <button class="btn" value="cancel" autofocus>Скасувати</button>
            <button class="btn btn-primary" value="approve">Підтвердити</button>
        </div>
    </form>
</dialog>
<script>
    const confirmation = document.getElementById('confirmation');
    document.addEventListener('submit', event => {
        const form = event.target;
        const message = form.dataset.confirm;
        if (!message) return;
        if (!confirmation.showModal) {
            if (!window.confirm(message)) event.preventDefault();
            return;
        }
        event.preventDefault();
        confirmation.returnValue = '';
        document.getElementById('confirm-message').textContent = message;
        confirmation.onclose = () => {
            if (confirmation.returnValue !== 'approve') return;
            delete form.dataset.confirm;
            try { form.requestSubmit(event.submitter || undefined); }
            finally { form.dataset.confirm = message; }
        };
        confirmation.showModal();
    });
    const menu = document.getElementById('menu'), shade = document.getElementById('shade');
    function toggleMenu(open) {
        document.body.classList.toggle('menu-open', open);
        menu.setAttribute('aria-expanded', open);
        shade.hidden = !open;
        (open ? document.querySelector('#sidebar [aria-current]') : menu).focus();
    }
    menu.onclick = () => toggleMenu(true);
    shade.onclick = () => toggleMenu(false);
    @if($active === 'lab')
    const sections = Array.from(document.querySelectorAll('[data-section]'));
    function markSection() {
        const selected = sections.find(link => link.dataset.section === location.hash) || sections[0];
        sections.forEach(link => link.removeAttribute('aria-current'));
        selected.setAttribute('aria-current', 'page');
    }
    markSection();
    window.addEventListener('hashchange', markSection);
    sections.forEach(link => link.addEventListener('click', () => {
        if (!shade.hidden) toggleMenu(false);
    }));
    @endif
    document.addEventListener('keydown', e => {
        if (!shade.hidden && e.key === 'Escape') toggleMenu(false);
    });
    for (const field of document.querySelectorAll('[data-table-search]')) {
        const rows = document.querySelectorAll(field.dataset.tableSearch+' tbody tr');
        field.oninput = () => {
            for (const row of rows) row.hidden = !row.textContent.toLowerCase().includes(field.value.trim().toLowerCase());
        };
    }
</script>
</body>
</html>
