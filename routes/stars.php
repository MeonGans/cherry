<?php

use App\Http\Controllers\Stars\Admin\StarsController;
use App\Http\Controllers\Stars\Bot\WebhookController;
use App\Http\Controllers\Stars\Human\SyncController;
use App\Http\Controllers\Stars\Mini\AccountController;
use App\Services\Stars\Access\Module;
use Illuminate\Support\Facades\Route;

Route::prefix('stars')->name('stars.')->middleware(Module::class)->group(function () {
    Route::prefix('admin')->middleware(['web', 'admin.auth'])->controller(StarsController::class)->group(function () {
        Route::get('/', 'index')->name('admin');
        foreach (['students', 'learning', 'ledger'] as $page) {
            Route::get($page, 'index')->name($page);
        }
        Route::match(['post', 'delete'], 'sync-token', 'token')->name('token');
        Route::post('students/import', 'import')->name('import');
        Route::post('students/{student}/rebind', 'rebind')->whereNumber('student')->name('rebind');
        Route::post('human/file', 'file')->name('file');
        Route::put('human/courses/{course}', 'toggle')->whereNumber('course')->name('toggle');
        Route::post('human/runs/{run}/publish', 'publish')->whereNumber('run')->name('publish');
        Route::post('human/revisions/{revision}/decision', 'decision')->whereNumber('revision')->name('decision');
        Route::post('ledger/grants', 'grant')->name('grant');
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
        Route::get('mini/history', 'history')->name('history');
    });
});
