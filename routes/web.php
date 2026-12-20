<?php

use App\Http\Controllers\AuthController;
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
});
