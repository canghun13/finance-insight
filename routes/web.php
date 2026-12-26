<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AdminFinancialAutomationController;
use App\Http\Controllers\PasswordRecoveryController;
use App\Http\Middleware\RequireAdministrator;
use App\Http\Middleware\VerifySessionPassword;
use App\Http\Middleware\RequireVerifiedEmail;
use Illuminate\Http\Request;
use App\Http\Controllers\WatchlistController;
use App\Http\Controllers\WatchlistGroupController;
use App\Http\Controllers\WatchlistDisclosureController;
use App\Http\Controllers\ScreenerPresetController;
use App\Http\Controllers\ComparisonPresetController;
use App\Http\Middleware\PreventAuthCaching;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->view('app')->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
});

Route::get('/email/verify/{id}/{hash}', function (Request $request, int $id, string $hash) {
    \Illuminate\Support\Facades\DB::transaction(function () use ($request, $id, $hash) {
        $user = \App\Models\User::whereKey($id)->lockForUpdate()->firstOrFail();
        abort_if($user->is_suspended || ! hash_equals(sha1($user->getEmailForVerification()), $hash) || ! is_string($user->email_verification_nonce) || ! is_string($request->query('nonce')) || ! hash_equals($user->email_verification_nonce, $request->query('nonce')) || $user->hasVerifiedEmail(), 403);
        $user->email_verified_at = now();
        $user->email_verification_nonce = null;
        $user->save();
        event(new \Illuminate\Auth\Events\Verified($user));
    });
    return redirect()->to(url('/').'?email_verified=1');
})->middleware(['signed', 'throttle:6,1'])->name('verification.verify');

Route::prefix('api')->middleware(PreventAuthCaching::class)->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/forgot-password', [PasswordRecoveryController::class, 'request'])->middleware('throttle:password-recovery');
    Route::post('/reset-password', [PasswordRecoveryController::class, 'reset'])->middleware('throttle:password-recovery');
    Route::get('/session', [AuthController::class, 'session'])->middleware(VerifySessionPassword::class);
    Route::middleware(['auth', VerifySessionPassword::class])->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/email/verification-notification', function (Request $request) {
            if (! $request->user()->hasVerifiedEmail()) {
                try { $request->user()->sendEmailVerificationNotification(); }
                catch (\Throwable $exception) { return response()->json(['message' => '메일을 보내지 못했습니다. 나중에 다시 시도해 주세요.'], 503); }
            }
            return response()->json(['message' => '인증 메일을 보냈습니다.']);
        })->middleware('throttle:3,1');
        Route::patch('/account', [AccountController::class, 'update'])->middleware('throttle:account');
        Route::put('/account/password', [AccountController::class, 'password'])->middleware('throttle:account');
        Route::delete('/account', [AccountController::class, 'destroy'])->middleware('throttle:account');
        Route::middleware(RequireVerifiedEmail::class)->group(function () {
        Route::get('/comparison-presets', [ComparisonPresetController::class, 'index']);
        Route::post('/comparison-presets', [ComparisonPresetController::class, 'store']);
        Route::put('/comparison-presets/{id}', [ComparisonPresetController::class, 'update'])->whereNumber('id');
        Route::delete('/comparison-presets/{id}', [ComparisonPresetController::class, 'destroy'])->whereNumber('id');
        Route::get('/screener-presets', [ScreenerPresetController::class, 'index']);
        Route::post('/screener-presets', [ScreenerPresetController::class, 'store']);
        Route::put('/screener-presets/{id}', [ScreenerPresetController::class, 'update'])->whereNumber('id');
        Route::delete('/screener-presets/{id}', [ScreenerPresetController::class, 'destroy'])->whereNumber('id');
        Route::prefix('admin')->middleware([RequireAdministrator::class, 'throttle:admin'])->group(function () {
            Route::get('/dashboard', [AdminController::class, 'dashboard']);
            Route::get('/users', [AdminController::class, 'users']);
            Route::get('/users/{id}', [AdminController::class, 'show'])->whereNumber('id');
            Route::patch('/users/{id}', [AdminController::class, 'update'])->whereNumber('id');
            Route::patch('/users/{id}/role', [AdminController::class, 'role'])->whereNumber('id');
            Route::patch('/users/{id}/password-reset', [AdminController::class, 'passwordReset'])->whereNumber('id')->middleware('throttle:3,1');
            Route::delete('/users/{id}', [AdminController::class, 'destroy'])->whereNumber('id');
            Route::patch('/users/{id}/status', [AdminController::class, 'status'])->whereNumber('id');
            Route::get('/activities', [AdminController::class, 'activities']);
            Route::get('/financial-automation', [AdminFinancialAutomationController::class, 'index']);
            Route::get('/financial-automation/event', [AdminFinancialAutomationController::class, 'event']);
            Route::patch('/financial-automation/discovery/{id}/resume', [AdminFinancialAutomationController::class, 'resumeDiscovery'])->whereNumber('id');
            Route::get('/financial-automation/{id}', [AdminFinancialAutomationController::class, 'show'])->whereNumber('id');
            Route::post('/financial-automation', [AdminFinancialAutomationController::class, 'store']);
            Route::patch('/financial-automation/{id}', [AdminFinancialAutomationController::class, 'control'])->whereNumber('id');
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
});
