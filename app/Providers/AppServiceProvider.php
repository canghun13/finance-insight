<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Auth\Notifications\VerifyEmail::createUrlUsing(
            fn ($user) => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'verification.verify',
                now()->addMinutes(60),
                [
                    'id' => $user->getKey(),
                    'hash' => sha1($user->getEmailForVerification()),
                    'nonce' => $user->email_verification_nonce,
                ]
            )
        );

        \Illuminate\Auth\Notifications\ResetPassword::createUrlUsing(
            fn ($user, $token) => rtrim(config('app.url'), '/').'/?'.http_build_query([
                'view' => 'reset-password',
                'token' => $token,
                'email' => $user->getEmailForPasswordReset(),
            ], '', '&', PHP_QUERY_RFC3986)
        );

        \Illuminate\Auth\Notifications\VerifyEmail::toMailUsing(
            fn ($user, $url) => (new \Illuminate\Notifications\Messages\MailMessage)
                ->subject('[Finance Insight] 이메일 인증 안내')
                ->greeting('Finance Insight 이메일 인증')
                ->line('아래 버튼을 눌러 이메일 인증을 완료해 주세요.')
                ->action('이메일 인증하기', $url)
                ->line('본인이 요청하지 않았다면 이 메일을 무시해 주세요.')
                ->salutation('Finance Insight 드림')
        );

        \Illuminate\Auth\Notifications\ResetPassword::toMailUsing(
            fn ($user, $token) => (new \Illuminate\Notifications\Messages\MailMessage)
                ->subject('[Finance Insight] 비밀번호 재설정 안내')
                ->greeting('Finance Insight 비밀번호 재설정')
                ->line('아래 버튼을 눌러 비밀번호를 재설정해 주세요.')
                ->action(
                    '비밀번호 재설정',
                    rtrim(config('app.url'), '/').'/?'.http_build_query([
                        'view' => 'reset-password',
                        'token' => $token,
                        'email' => $user->getEmailForPasswordReset(),
                    ], '', '&', PHP_QUERY_RFC3986)
                )
                ->line('이 링크는 60분 동안 유효하며 한 번만 사용할 수 있습니다.')
                ->line('본인이 요청하지 않았다면 이 메일을 무시해 주세요.')
                ->salutation('Finance Insight 드림')
        );

        RateLimiter::for('password-recovery', function (Request $request) {
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(trim($email)) : '';

            return [
                Limit::perMinute(10)->by('ip:'.$request->ip()),
                Limit::perMinute(3)->by('email:'.hash('sha256', $email)),
            ];
        });

        RateLimiter::for('company-directory', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        RateLimiter::for('financial-screener', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        RateLimiter::for('watchlist-disclosures', fn (Request $request) => Limit::perMinute(30)->by((string) ($request->user()?->id ?? $request->ip())));

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        RateLimiter::for('admin', fn (Request $request) => Limit::perMinute(60)->by((string) $request->user()->id));

        RateLimiter::for('account', fn (Request $request) => [
            Limit::perMinute(10)->by('user:'.$request->user()->id),
            Limit::perMinute(30)->by('ip:'.$request->ip()),
        ]);

        RateLimiter::for('login', function (Request $request) {
            $email = $request->input('email');
            $email = is_string($email) ? mb_strtolower(trim($email)) : '';

            return [
                Limit::perMinute(20)->by('ip:'.$request->ip()),
                Limit::perMinute(5)->by('account:'.hash('sha256', $email)),
            ];
        });
    }
}