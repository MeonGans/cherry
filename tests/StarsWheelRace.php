<?php

// Standalone, disposable MySQL only. Create synthetic classes, never change the pilot.
use App\Services\Stars\Catalog;
use App\Services\Stars\ClassAccess;
use App\Services\Stars\Fireflies;
use App\Services\Stars\LedgerService;
use App\Services\Stars\Profile;
use App\Services\Stars\Shop;
use App\Services\Stars\StarsClock;
use App\Services\Stars\TicketService;
use App\Services\Stars\WheelAdapter;
use App\Services\Stars\WheelService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Process\Process;
use Tests\StarsWheelFixture;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
StarsWheelFixture::mysql();
Http::preventStrayRequests();
config(['stars.outbound' => false, 'stars.teacher' => 1, 'session.driver' => 'array']);

function wheelRequest(array $data, ?string $token = null): Request
{
    $request = Request::create('https://localhost/stars/test', 'POST', $data);
    $request->headers->set('Idempotency-Key', (string) Str::uuid());
    $route = (new Route('POST', 'stars/test', fn () => null))->name($token ? 'stars.buy' : 'stars.command');
    $request->setRouteResolver(fn () => $route);
    if ($token) {
        $request->headers->set('Authorization', 'Bearer '.$token);
    } else {
        $request->setLaravelSession(app('session')->driver());
        $request->session()->put('admin_logged_in', true);
    }

    return $request;
}

if (isset($argv[1])) {
    [$bot,$time,$task,$id,$body,$token] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    config(['stars.bot' => $bot]);
    if ($time) {
        Carbon::setTestNow($time);
    }
    $request = wheelRequest($body, $token);
    try {
        echo match ($task) {
            'buy' => app(TicketService::class)->buy($request, $id) ? 'ticket' : 'error',
            'shop' => app(Shop::class)->buy($request) ? 'shop' : 'error',
            'answer' => 'points/'.app(Fireflies::class)->play($request, $id)['points'],
            'spin' => 'spin/'.app(WheelService::class)->command($request, $id, 'spin')['spin_id'],
            'finish' => 'refund/'.app(WheelService::class)->command($request, $id, 'finish')['total'],
        };
    } catch (HttpExceptionInterface $e) {
        echo $e->getStatusCode();
    }
    exit;
}

function checkWheel(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

function raceWheel(array $input, ?CarbonImmutable $deadline = null): array
{
    $workers = [];
    try {
        DB::transaction(function () use (&$workers, $input, $deadline) {
            ClassAccess::current(true);
            for ($i = 0; $i < 2; $i++) {
                $worker = new Process([PHP_BINARY, __FILE__, 'worker']);
                $worker->setInput(json_encode(isset($input['pair']) ? $input['pair'][$i] : $input, JSON_THROW_ON_ERROR));
                $worker->start();
                $workers[] = $worker;
            }
            $until = microtime(true) + 15;
            do {
                $blocked = DB::selectOne('SELECT COUNT(DISTINCT requesting_thread_id) AS n
                    FROM performance_schema.data_lock_waits WHERE blocking_thread_id=PS_CURRENT_THREAD_ID()')->n;
                if ($blocked === 2) {
                    if ($deadline) {
                        checkWheel(StarsClock::now()->lt($deadline), 'Workers reached the barrier too late');
                        while (StarsClock::now()->lt($deadline)) {
                            usleep(25000);
                        }
                    }

                    return;
                }
                usleep(50000);
            } while (microtime(true) < $until);
            throw new RuntimeException('Missing two concurrent class lock waiters');
        });
        $answers = [];
        foreach ($workers as $worker) {
            checkWheel($worker->wait() === 0, 'Worker failed: '.$worker->getErrorOutput());
            $answers[] = trim($worker->getOutput());
        }
        sort($answers);

        return $answers;
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
    }
}

foreach ([30, 32, 47, 31, 35] as $price) {
    $late = $price === 31;
    $time = match ($price) {
        30, 32 => '2026-12-21 13:59:59 UTC',
        47 => '2027-05-18 08:29:59 UTC',
        35 => '2026-12-21 10:00:00 UTC',
        default => null,
    };
    Carbon::setTestNow($time);
    $now = StarsClock::now()->startOfSecond();
    $close = $now->addSeconds($late ? 6 : 1);
    $bot = 'r'.bin2hex(random_bytes(5));
    config(['stars.bot' => $bot]);
    DB::table('stars_classes')->insert(['code' => $bot, 'bot_key' => $bot, 'name' => 'Synthetic race', 'teacher_user_id' => 1, 'created_at' => $now, 'updated_at' => $now]);
    $class = ClassAccess::current();
    $fields = $class->fields();
    $class->rows('human_terms')->insert($fields + ['year_start' => 2026, 'term_no' => 1, 'published_at' => $now]);
    $period = $class->rows('semesters')->insertGetId($fields + ['starts_at' => $now->subMonth(), 'name' => 'Race']);
    $event = $class->rows('wheel_events')->insertGetId($fields + ['semester_id' => $period, 'name' => 'Race', 'status' => 'planned']);
    $exchange = $class->rows('exchanges')->insertGetId($fields + ['event_id' => $event, 'opens_at' => $now->subDay(), 'closes_at' => $close,
        'remind_at' => $close->subHours(3), 'ticket_price' => $price, 'status' => 'scheduled']);
    [$student,$token] = StarsWheelFixture::student($class, random_int(10000, 99999999));
    app(LedgerService::class)->grant(wheelRequest(['students' => [$student], 'amount' => $price, 'note' => 'Race', 'confirmed' => 1]));
    $buy = ['quantity' => 1, 'version' => 1, 'ticket_price' => $price];
    if ($price === 35) {
        DB::transaction(function () use ($student) {
            $locked = ClassAccess::current(true);
            Catalog::seed($locked);
            Profile::initialize($locked, $student);
        });
        $items = Shop::catalog($class, $class->activeStudents()->find($student))['items'];
        $product = collect($items)->firstWhere('paid_price', 20);
        $basket = ['items' => [['item_id' => $product['item_id'], 'quote' => $product['quote']]], 'total' => 20, 'balance' => 35];
        $pair = raceWheel(['pair' => [[$bot, $time, 'buy', $exchange, $buy, $token], [$bot, $time, 'shop', 0, $basket, $token]]]);
        $balance = $class->rows('students')->value('balance');
        checkWheel($pair[0] === '409' && (($pair[1] === 'shop' && $balance === 15) || ($pair[1] === 'ticket' && $balance === 0))
            && $class->rows('order_lines')->count() + $class->rows('tickets')->count() === 1, 'Checkout race');
        echo 'PASS ticket vs shop, two waiters, '.implode(', ', $pair).", balance $balance\n";
        $service = app(Fireflies::class);
        $game = $service->play(wheelRequest([], $token));
        for ($level = 1; $level <= 5; $level++) {
            $answer = ['level' => $level, 'version' => $game['version'], 'positions' => $game['sequence']];
            if ($level < 5) {
                $game = $service->play(wheelRequest($answer, $token), $game['game']);
            }
        }
        $pair = raceWheel([$bot, $time, 'answer', $game['game'], $answer, $token]);
        checkWheel($pair === ['409', 'points/1'] && $class->rows('firefly_rewards')->count() === 1
            && $class->rows('students')->value('balance') === $balance + 1 && $class->rows('transactions')->where('kind', 'firefly')->count() === 1, 'Weekly payout race');
        echo "PASS level five, two waiters, one reward and one credit\n";

        continue;
    }
    $answers = raceWheel([$bot, $time, 'buy', $exchange, $buy, $token], $late ? $close : null);
    checkWheel($answers === ($late ? ['409', '409'] : ['409', 'ticket']), 'Unexpected purchases: '.implode(',', $answers));
    checkWheel($class->rows('tickets')->count() === ($late ? 0 : 1) && $class->rows('transactions')->where('kind', 'ticket')->count() === ($late ? 0 : 1)
        && $class->rows('students')->value('balance') === ($late ? $price : 0), 'Wrong ledger');
    echo "PASS $close UTC, price $price, two InnoDB waiters, ".implode(', ', $answers)."\n";
    if ($late) {
        checkWheel($class->rows('semesters')->count() === 2 && $class->rows('exchanges')->value('status') === 'closed', 'Transition rolled back');

        continue;
    }
    if (in_array($price, [30, 32, 47], true)) {
        Carbon::setTestNow($close);
        if ($price === 32) {
            $product = $class->rows('products')->insertGetId($fields + ['name' => 'Lion Mini', 'quantity' => 1, 'value' => 0]);
            app(WheelAdapter::class)->save(wheelRequest(['kind' => 'physical', 'product_id' => $product, 'quantity' => 1]), $event);
        } else {
            app(WheelAdapter::class)->save(wheelRequest(['kind' => 'stars', 'stars_amount' => 50, 'quantity' => 1]), $event);
        }
        app(WheelService::class)->command(wheelRequest([]), $event, 'start');
        $ticket = $class->rows('tickets')->value('id');
        if ($price === 47) {
            $preview = app(WheelService::class)->preview($class, $event);
            $pair = raceWheel(['pair' => [
                [$bot, $close->toIso8601String(), 'finish', $event, $preview + ['confirmed' => true], null],
                [$bot, $close->toIso8601String(), 'spin', $event, ['ticket_id' => $ticket], null],
            ]]);
            $refunded = $pair[1] === 'refund/47';
            checkWheel($pair[0] === '409' && ($refunded || str_starts_with($pair[1], 'spin/'))
                && $class->rows('tickets')->value('status') === ($refunded ? 'refunded' : 'used')
                && $class->rows('wheel_prizes')->value('remaining_qty') === (int) $refunded
                && $class->rows('spins')->count() === (int) ! $refunded
                && $class->rows('transactions')->whereIn('kind', ['wheel_stars', 'ticket_return'])->count() === 1
                && $class->rows('students')->value('balance') === ($refunded ? 47 : 50), 'Spin vs finish');
            echo "PASS spin vs finish, two waiters, one settlement ($pair[1])\n";

            continue;
        }
        $spins = raceWheel([$bot, $close->toIso8601String(), 'spin', $event, ['ticket_id' => $ticket], null]);
        if ($price === 32) {
            checkWheel($spins[0] === $spins[1] && $spins[0] === 'spin/'.$class->rows('spins')->sole()->id
                && $class->rows('products')->value('quantity') === 0 && $class->rows('product_allocations')->value('quantity') === 0
                && $class->rows('tickets')->value('status') === 'used', 'Duplicate physical prize');
            echo "PASS last physical unit, two InnoDB waiters, one spin, product and allocation 0\n";

            continue;
        }
        checkWheel($spins[0] === $spins[1] && $spins[0] === 'spin/'.$class->rows('spins')->sole()->id
            && $class->rows('wheel_prizes')->value('remaining_qty') === 0 && $class->rows('students')->value('balance') === 50
            && $class->rows('transactions')->where('kind', 'wheel_stars')->count() === 1, 'Duplicate spin or overdrawn stock');
        echo "PASS final unit, two InnoDB waiters, same result, one spin, one +50, stock 0\n";
    }
}
