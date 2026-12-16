<!doctype html>
<html lang="uk">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#101022">
    <meta name="robots" content="noindex">
    <title>@yield('title', 'Тест з Python') · 9 клас · Cherry Camp</title>
    <link rel="icon" href="{{ asset('assets/python-test/cherries.svg') }}" type="image/svg+xml">
    <link rel="stylesheet" href="{{ asset('assets/python-test/test.css') }}">
</head>
<body>
<header class="topbar">
    <div class="brand"><img src="{{ asset('assets/python-test/cherries.svg') }}" width="35" height="33" alt="">Cherry Camp</div>
    <button class="help" type="button" aria-haspopup="dialog" onclick="document.getElementById('help').showModal()">
        <svg class="icon" aria-hidden="true" viewBox="0 0 24 24">
            <circle cx="12" cy="12" r="9.3"/><path d="M9.4 9a2.65 2.65 0 1 1 4.3 2.2C12.6 12 12 12.3 12 13.5M12 17h.01"/>
        </svg>
        Як пройти тест?
    </button>
</header>
<dialog id="help" class="panel" aria-labelledby="help-heading">
    <h2 id="help-heading">Як пройти тест?</h2>
    <ol>
        <li>Введи ім’я, вибери клас і підгрупу.</li>
        <li>У кожному запитанні вибери одну відповідь. За кожну правильну відповідь отримаєш 0,5 бала.</li>
        <li>Щоб змінити відповідь, натисни номер запитання або кнопку «Назад».</li>
        <li>Натисни «Завершити тест» і підтвердь надсилання. Результат побачите ти й учитель.</li>
    </ol>
    <form method="dialog"><button class="primary" autofocus>Зрозуміло</button></form>
</dialog>
@yield('content')
</body>
</html>
