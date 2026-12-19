# Stars 2.0 · Стан між сесіями Codex

### Карта хоста до змін · крок 1

| Ділянка | Перевірено | Підключення |
|---|---|---|
| Вхід | AdminAuthController, middleware admin.auth, сесія admin_logged_in. Guard web посилається на App\Models\User, учасника табору без HasApiTokens. Адміністратора з PK та Gate немає | Зберегти вхід. Один серверний ідентифікатор учителя, клас як власник PAT Sanctum. Не прив’язувати вчителя до учасника табору |
| Маршрути й Blade | RouteServiceProvider, routes/web.php, routes/api.php, layouts.app і layouts.nav, готові public/assets | Одна реєстрація routes/stars.php, меню, окремо закрити /api/user для PAT класу |
| БД | На окремому MySQL 8.0.30 міграції хоста пройшли. InnoDB, utf8mb4_unicode_ci, без префікса, STRICT_TRANS_TABLES, ONLY_FULL_GROUP_BY. users, products, personal_access_tokens мають bigint unsigned | Одне стандартне підключення. Фізичний FK на PAT, логічний ідентифікатор єдиного адміністратора |
| Колесо | Product.quantity, FortuneController@index формує сектори, FortuneTwoController@pickUniquePrizes і buildReelItems формують стрічку. fortune і fortune-two надсилають POST у catch, другий списує під блокуванням. Окремої моделі заходу й observer немає | Без змін у кроці 1. Зберегти native_wheel_key nullable |
| Черга й тести | sync, файловий кеш і сесії, Console/Kernel без задач. phpunit.xml примусово задає SQLite :memory: | Базово 16 тестів, 214 перевірок пройшли з -d extension=pdo_sqlite |

### Стан на 19.12.2026
| Крок | Статус | Перевірка / результат |
|---|---|---|
| 1. Дані, Telegram, HUMAN, облік | Виконано локально | Від імпорту до балансу й власної історії. Збіг 30/30, без Stars 1.0 |
| 2. Обмін, квитки, Колесо | Не розпочато | — |
| 3. Магазин, профіль, гра, сповіщення | Не розпочато | — |
| 4. Альфа й запуск | Не розпочато | — |

- Гілка `codex/stars-core`, база `master` 81e4f1d6f5904ceb4e7feca67b32a1a502c1dd8c. Зміни незакомічені. Вхідні docs/ і tools/human-extension/ не відстежувалися Git.
- CLI 8.3.30, профіль OSPanel Default — Apache 2.4, PHP 8.1.9, MySQL 8.0. Реальні web SAPI та cron не перевірено. `composer show --locked` окремо для Laravel 10.48.8, Sanctum 3.3.3, Guzzle 7.8.1, Intervention Image 3.0.0. `composer check-platform-reqs --lock` пройшов.
- Підключення в app/Providers/RouteServiceProvider.php, routes/stars.php, routes/api.php, app/Exceptions/Handler.php, resources/views/layouts/nav.blade.php. Нові app/Http/Controllers/Stars/, resources/views/stars/{admin,mini}/, app/Models/Stars/SchoolClass.php.
- У app/Services/Stars/ — ClassAccess, Access/{Module,Roster,Activation,MiniSession,StarsErrors}, InitDataVerifier, TelegramClient, StarsClock, SemesterService, Actions, LedgerService, HumanSnapshot, HumanSyncService. PAT на 30 днів, зв’язка класу й учителя має складений FK. FK на users не існує через відсутність моделі адміністратора.
- config/stars.php — STARS_ENABLED, STARS_STUDENTS_ENABLED, STARS_OUTBOUND_ENABLED початково false. STARS_TEACHER_ID і STARS_BOT_KEY мають збігатися з класом. STARS_ACTIVATION_KEY, STARS_BOT_TOKEN, STARS_WEBHOOK_SECRET окремо на сервері. Тільки HTTPS. Формат JSON описано в «Учні».
- database/migrations/2026_12_19_000001…000005 — access, ledger, human, notices, initialize_stars_pilot. Чистий семестр 2026/27, захід і обмін у draft. Початок 21.12 о 10:00 за Києвом умовний, закриття о 16:00, ціна 30. Підтвердити в кроці 2.
- 20 таблиць із префіксом stars_ — classes, students, memberships, activation_codes, sync_tokens, mini_sessions, bot_updates, actions, semesters, wheel_events, exchanges, transactions, human_terms, human_courses, human_roster, human_runs, human_revisions, human_grades, outbox, notices. Події пишуться в notices. Доставка належить кроку 3.
- Окремий MySQL 8.0.30 на 127.0.0.1 порту 33761, БД stars_isolated. `php artisan migrate --no-interaction`, `php artisan migrate:rollback --step=5 --no-interaction`, повторна міграція успішні. 50 FK, 23 CHECK. Відмову FK та CHECK перевірено. Екземпляр зупинено, тимчасові файли прибрано.
- `php -d extension=pdo_sqlite vendor/bin/phpunit --no-progress` на PHP 8.3.30 — 30 тестів, 852 перевірки, 0 помилок. SQLite у пам’яті, кеш, сесії та пошта array, черга sync, Http::fake. Регресія обох екранів Колеса пройшла.
- `php -d extension=pdo_sqlite vendor/bin/phpunit --no-progress --filter StarsCore` — tests/Feature/StarsCoreTest.php, 14/638 на SQLite. З STARS_TEST_MYSQL=1 і тимчасовим STARS_TEST_PASSWORD на підготовленій ізольованій БД — 14/610, 0 помилок.
- `C:/OSPanel/modules/php/PHP_8.1/php.exe -n -d extension_dir=C:/OSPanel/modules/php/PHP_8.1/ext -d extension=mbstring -d extension=pdo_sqlite -d extension=openssl -d extension=fileinfo vendor/bin/phpunit --filter StarsCore --no-progress` — 14/638. Виправлено сумісність із tzdata 2022.1.
- `php tests/StarsActivationRace.php` з APP_ENV=testing і тими ж тестовими параметрами MySQL — 2 процеси одночасно чекали блокування, 2 commit, 1 використаний код і 1 прив’язка. Перевірено повтор webhook, чужі ресурси, initData, відкликання PAT і сесій, заборону публікації через PAT.
- Чотири SELECT fixtures/verify_first_run.sql до й після публікації одного UUID — 882 числа, 3 NA, 0 вимкнених, 3 424 + 104 + 45 = 3 573 ⭐, проведено 0 → 3 573. Нуль винятків. Суми delta і earned_delta звірено по кожному. Повтор, новий UUID і перестановка учнів дали +0.
- Перевірено неповні й застарілі пакети, дублікати, вимкнення підгруп, +3, відкладення, заміну кандидата, подвійне підтвердження, 2 − 5 = −3 і +6 = 3, нульову різницю, 12 × 5, повний відкат після штучної помилки й повтор публікації.
- tools/human-extension/ 0.4.0 — manifest, popup, scoring, нові sync.js і worker.js, README. `node tests/stars-extension.test.cjs` — 2/2, 1 093 − 211 = 882, хронологія, зіставлення, обмеження worker. [Дозвіл Chrome діє на хост](https://developer.chrome.com/docs/extensions/develop/concepts/match-patterns), worker має тільки GET context та POST sync.
- `php artisan route:cache`, `php artisan route:list --path=stars`, `php artisan route:clear` з окремим APP_ROUTES_CACHE — 19 маршрутів. `php -l` для 31 файла, Pint для 28 нових, `node --check` для 6 JS, синтаксис 2 вбудованих скриптів, `git diff --check` успішні. Збірка Vite не потрібна.
- **До публічного запуску** усунути ризик PIN у коді хоста, перевірити захист входу, оновити стек окремою роботою. `composer audit --locked` — 135 повідомлень для 19 пакетів, зокрема критичне для Laravel. З `--no-dev --format=summary` — 128 для 16. Пакети не оновлено.
- [Laravel 10](https://laravel.com/docs/10.x/releases) без підтримки безпеки з 04.02.2025, [PHP 8.1](https://www.php.net/eol.php) завершив підтримку 31.12.2025, [PHP 8.3](https://www.php.net/supported-versions.php) отримує виправлення безпеки до 31.12.2027.
- Не перевірено живі Chrome/HUMAN, Telegram, webhook, воркер, Plesk, проєктор. Реальних даних, відправлень і деплою не було. Наступна дія за окремим запитом — відкрити tasks/02-wheel.md та звірити стан кроку 1.
