<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\WatchlistController;
use App\Http\Middleware\PreventAuthCaching;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->view('app')->header('Cache-Control', 'no-store, private');
});

Route::prefix('api')->middleware(PreventAuthCaching::class)->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth');
    Route::get('/me', [AuthController::class, 'me'])->middleware('auth');
    Route::middleware('auth')->group(function () {
        Route::get('/watchlist', [WatchlistController::class, 'index']);
        Route::post('/watchlist/{corp_code}', [WatchlistController::class, 'store'])->where('corp_code', '[0-9]{8}');
        Route::delete('/watchlist/{corp_code}', [WatchlistController::class, 'destroy'])->where('corp_code', '[0-9]{8}');
    });
});
