<?php

use App\Http\Controllers\Stars\Admin\DesignController;
use App\Http\Controllers\Stars\Admin\ProductController;
use App\Http\Controllers\Stars\Admin\ShopController;
use App\Http\Controllers\Stars\Admin\StarsController;
use App\Http\Controllers\Stars\Bot\WebhookController;
use App\Http\Controllers\Stars\Human\SyncController;
use App\Http\Controllers\Stars\Mini\AccountController;
use App\Http\Controllers\Stars\Wheel\ProjectorController;
use App\Http\Controllers\Stars\Wheel\RehearsalController;
use App\Http\Controllers\Stars\Wheel\WheelController;
use App\Services\Stars\Access\Module;
use Illuminate\Support\Facades\Route;

if (config('stars.lab')) {
    Route::prefix('stars-test')->middleware('web')->controller(\App\Http\Controllers\AdminAuthController::class)->group(function () {
        Route::get('login', 'showLoginForm')->name('admin.login');
        Route::post('login', 'login')->middleware('throttle:5,1')->name('admin.login.submit');
        Route::post('logout', 'logout')->name('admin.logout');
        Route::redirect('/', '/stars-test/admin/lab')->name('admin.dashboard');
    });
}

Route::prefix(config('stars.lab') ? 'stars-test' : 'stars')->name('stars.')->middleware(Module::class)->group(function () {
    if (config('stars.lab')) {
        Route::view('sample', 'stars.sample')->name('sample.info');
        Route::post('lab/mirror', [\App\Services\Stars\Lab\Mirror::class, 'receive'])->middleware('throttle:60,1');
    }
    Route::prefix('admin')->middleware(['web', 'admin.auth'])->group(function () {
        if (config('stars.lab')) {
            Route::get('lab/messages', [\App\Http\Controllers\Stars\Admin\LabController::class, 'messages'])->name('lab.messages');
            Route::post('lab/messages/{sample}', [\App\Http\Controllers\Stars\Admin\LabController::class, 'sendSample'])
                ->middleware('throttle:30,1,stars-samples')->name('lab.messages.send');
            Route::get('lab', [\App\Http\Controllers\Stars\Admin\LabController::class, 'index'])->name('lab');
            Route::post('lab', [\App\Http\Controllers\Stars\Admin\LabController::class, 'run'])->name('lab.run');
            Route::post('lab/snapshots', [\App\Http\Controllers\Stars\Admin\LabController::class, 'snapshot'])->name('lab.snapshot');
        }
        Route::controller(StarsController::class)->group(function () {
            Route::get('/', 'index')->name('admin');
            foreach (['students', 'learning', 'ledger'] as $page) {
                Route::get($page, 'index')->name($page);
            }
            Route::match(['post', 'delete'], 'sync-token', 'token')->name('token');
            Route::post('students/import', 'import')->name('import');
            Route::post('students/{student}/rebind', 'rebind')->whereNumber('student')->name('rebind');
            Route::put('students/{student}/pending/{course}', 'changePending')->whereNumber(['student', 'course'])->name('pending');
            Route::post('human/file', 'file')->name('file');
            Route::put('human/courses/{course}', 'toggle')->whereNumber('course')->name('toggle');
            Route::post('human/runs/{run}/publish', 'publish')->whereNumber('run')->name('publish');
            Route::post('human/revisions/{revision}/decision', 'decision')->whereNumber('revision')->name('decision');
            Route::post('ledger/grants', 'grant')->name('grant');
        });
        Route::controller(DesignController::class)->group(function () {
            Route::get('settings/appearance', 'appearance')->name('appearance');
            Route::post('settings/appearance', 'publish')->name('design.publish');
            Route::post('shop/collections', 'collection')->name('design.collection');
            Route::post('shop/items', 'item')->name('design.item');
        });
        Route::get('games', [ShopController::class, 'games'])->name('games');
        Route::prefix('wheel/products')->controller(ProductController::class)->group(function () {
            Route::get('/', 'index')->name('products');
            Route::post('/', 'store')->name('products.store');
            Route::put('{product}', 'update')->whereNumber('product')->name('products.update');
        });
        Route::prefix('shop')->controller(ShopController::class)->group(function () {
            Route::get('/', 'index')->name('shop');
            Route::post('prices/{item}', 'price')->whereNumber('item')->name('price');
            Route::post('discounts', 'discount')->name('discount');
            Route::post('orders/{order}/refund', 'refund')->whereNumber('order')->name('refund');
            Route::post('weeks', 'week')->name('week');
        });
        Route::prefix('wheel/rehearsal/{event}')->where(['event' => '[0-9]+'])->controller(RehearsalController::class)->group(function () {
            Route::get('/', 'index')->name('rehearsal');
            Route::get('screen', 'screen')->name('rehearsal.screen');
            Route::get('state', 'state')->name('rehearsal.state');
            Route::post('{step}', 'update')->whereIn('step', ['start', 'spin', 'shown', 'claim', 'finish'])->name('rehearsal.update');
        });
        Route::controller(WheelController::class)->group(function () {
            Route::get('settings', 'index')->name('settings');
            Route::get('wheel', 'index')->name('wheel');
            Route::get('wheel/reminder', 'reminder')->name('reminder');
            Route::post('wheel/events', 'create')->name('event');
            Route::post('wheel/spins/{spin}/claim', 'claim')->whereNumber('spin')->name('claim');
            Route::prefix('wheel/events/{event}')->where(['event' => '[0-9]+'])->group(function () {
                Route::put('exchange', 'exchange')->name('exchange');
                Route::put('prizes', 'prizes')->name('prizes');
                Route::post('tickets/{ticket}/void', 'cancel')->whereNumber('ticket')->name('void');
                Route::get('preview', 'preview')->name('preview');
                Route::post('claim-many', 'claimMany')->name('claim-many');
                Route::post('{command}', 'command')->whereIn('command', ['start', 'skip', 'spin', 'shown', 'finish'])->name('command');
            });
        });
    });

    Route::middleware(['web', 'admin.auth'])->group(function () {
        Route::get('wheel/{event}/screen', [ProjectorController::class, 'screen'])->whereNumber('event')->name('screen');
        Route::get('wheel/{event}/state', [ProjectorController::class, 'state'])->whereNumber('event')->name('state');
    });

    Route::prefix('api/human')->middleware(['throttle:30,1,human', 'auth:sanctum'])->group(function () {
        Route::get('context', [SyncController::class, 'context'])->name('human.context');
        Route::post('sync', [SyncController::class, 'sync'])->name('human.sync');
    });

    Route::post('bot/{botKey}/webhook', WebhookController::class)->name('webhook');
    Route::controller(AccountController::class)->middleware('throttle:240,1,mini')->group(function () {
        Route::get('app', 'app')->name('app');
        Route::post('mini/session', 'session')->name('session');
        Route::get('mini/me', 'me')->name('me');
        Route::get('mini/profile', 'profile')->name('mini.profile');
        Route::get('mini/profile/preview', 'classmates')->name('mini.preview');
        Route::get('mini/classmates/{key?}', 'classmates')->name('mini.classmates');
        Route::post('mini/profile', 'save')->name('mini.save');
        Route::post('mini/shop', 'purchase')->name('mini.shop');
        Route::post('mini/notifications', 'settings')->name('mini.notifications');
        Route::post('mini/notices/{notice}/seen', 'seen')->whereNumber('notice')->name('mini.seen');
        Route::post('mini/fireflies', 'start')->name('mini.start');
        Route::post('mini/fireflies/{game}/answer', 'answer')->whereNumber('game')->name('mini.answer');
        Route::post('mini/fireflies/{game}/exit', 'answer')->whereNumber('game')->name('mini.exit');
        Route::get('mini/history', 'history')->name('history');
        Route::get('mini/tickets', 'tickets')->name('tickets');
        Route::post('mini/exchanges/{exchange}/tickets', 'buy')->whereNumber('exchange')->name('buy');
    });
});
