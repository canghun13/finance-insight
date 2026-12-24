<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminController;
use App\Http\Middleware\RequireAdministrator;
use App\Http\Middleware\VerifySessionPassword;
use App\Http\Controllers\WatchlistController;
use App\Http\Controllers\WatchlistGroupController;
use App\Http\Controllers\WatchlistDisclosureController;
use App\Http\Controllers\ScreenerPresetController;
use App\Http\Controllers\ComparisonPresetController;
use App\Http\Middleware\PreventAuthCaching;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->view('app')->header('Cache-Control', 'no-store, private');
});

Route::prefix('api')->middleware(PreventAuthCaching::class)->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::get('/session', [AuthController::class, 'session'])->middleware(VerifySessionPassword::class);
    Route::middleware(['auth', VerifySessionPassword::class])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/comparison-presets', [ComparisonPresetController::class, 'index']);
        Route::post('/comparison-presets', [ComparisonPresetController::class, 'store']);
        Route::put('/comparison-presets/{id}', [ComparisonPresetController::class, 'update'])->whereNumber('id');
        Route::delete('/comparison-presets/{id}', [ComparisonPresetController::class, 'destroy'])->whereNumber('id');
        Route::get('/screener-presets', [ScreenerPresetController::class, 'index']);
        Route::post('/screener-presets', [ScreenerPresetController::class, 'store']);
        Route::put('/screener-presets/{id}', [ScreenerPresetController::class, 'update'])->whereNumber('id');
        Route::delete('/screener-presets/{id}', [ScreenerPresetController::class, 'destroy'])->whereNumber('id');
        Route::patch('/account', [AccountController::class, 'update'])->middleware('throttle:account');
        Route::put('/account/password', [AccountController::class, 'password'])->middleware('throttle:account');
        Route::delete('/account', [AccountController::class, 'destroy'])->middleware('throttle:account');
        Route::prefix('admin')->middleware([RequireAdministrator::class, 'throttle:admin'])->group(function () {
            Route::get('/dashboard', [AdminController::class, 'dashboard']);
            Route::get('/users', [AdminController::class, 'users']);
            Route::get('/users/{id}', [AdminController::class, 'show'])->whereNumber('id');
            Route::patch('/users/{id}', [AdminController::class, 'update'])->whereNumber('id');
            Route::patch('/users/{id}/role', [AdminController::class, 'role'])->whereNumber('id');
            Route::delete('/users/{id}', [AdminController::class, 'destroy'])->whereNumber('id');
            Route::patch('/users/{id}/status', [AdminController::class, 'status'])->whereNumber('id');
            Route::get('/activities', [AdminController::class, 'activities']);
        });
        Route::get('/watchlist', [WatchlistController::class, 'index']);
        Route::post('/watchlist/bulk', [WatchlistGroupController::class, 'bulk']);
        Route::get('/watchlist-groups', [WatchlistGroupController::class, 'index']);
        Route::post('/watchlist-groups', [WatchlistGroupController::class, 'store']);
        Route::patch('/watchlist-groups/{id}', [WatchlistGroupController::class, 'update'])->whereNumber('id');
        Route::delete('/watchlist-groups/{id}', [WatchlistGroupController::class, 'destroy'])->whereNumber('id');
        Route::patch('/watchlist/{corp_code}/group', [WatchlistGroupController::class, 'move'])->where('corp_code', '[0-9]{8}');
        Route::post('/watchlist/{corp_code}', [WatchlistController::class, 'store'])->where('corp_code', '[0-9]{8}');
        Route::delete('/watchlist/{corp_code}', [WatchlistController::class, 'destroy'])->where('corp_code', '[0-9]{8}');
        Route::get('/watchlist-disclosures', [WatchlistDisclosureController::class, 'index'])->middleware('throttle:watchlist-disclosures');
        Route::post('/watchlist-disclosures/{corp_code}/{rcept_no}/read', [WatchlistDisclosureController::class, 'read'])->where(['corp_code' => '[0-9]{8}', 'rcept_no' => '[0-9]{14}'])->middleware('throttle:watchlist-disclosures');
    });
});
