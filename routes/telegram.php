<?php

use App\Http\Controllers\TelegramAppController;
use App\Http\Controllers\TelegramController;
use Illuminate\Support\Facades\Route;

// Telegram routes, taken from the host application's routes/web.php.
// Load this file inside the "web" middleware group (for example: require __DIR__.'/telegram.php'; in routes/web.php).

// Webhook: no CSRF token, the secret URL part and the secret header are checked instead
Route::post('/telegram/webhook/{secret}', [TelegramController::class, 'webhook'])->name('telegram.webhook')->middleware('throttle:600,1');

// Mini App: sign-in by Telegram signature, hand-off to the browser by a one-time link
Route::get('/tg', [TelegramAppController::class, 'show'])->name('tg.app');
Route::post('/tg/auth', [TelegramAppController::class, 'auth'])->name('tg.auth')->middleware('throttle:20,1');
Route::get('/tg/go/{token}', [TelegramAppController::class, 'go'])->name('tg.go')->middleware('throttle:20,1');

Route::middleware('auth')->group(function () {
    Route::get('/telegram', [TelegramController::class, 'show'])->name('telegram.show');
    Route::post('/telegram/link', [TelegramController::class, 'link'])->name('telegram.link')->middleware('throttle:10,1');
    Route::post('/telegram/unlink', [TelegramController::class, 'unlink'])->name('telegram.unlink');
    Route::post('/tg/handoff', [TelegramAppController::class, 'handoff'])->name('tg.handoff')->middleware('throttle:20,1');
});

// Temporary password created in the bot: shown once, on the website, to a super admin only
Route::middleware(['auth', 'role:super_admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/temp-password/{token}', [TelegramController::class, 'tempPassword'])->name('temp-password');
});
