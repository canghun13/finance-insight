<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->respond(function (Response $response) {
            if (request()->is('api/me') && $response->getStatusCode() === 401 && $response instanceof \Illuminate\Http\JsonResponse && request()->hasSession()) {
                $response->setData(['message' => 'Unauthenticated.', 'csrf_token' => request()->session()->token()]);
            }
            if (request()->is('api/register', 'api/login', 'api/logout', 'api/me', 'api/account', 'api/account/*', 'api/admin/*', 'api/watchlist', 'api/watchlist/*', 'api/watchlist-disclosures', 'api/watchlist-disclosures/*')) {
                $response->headers->set('Cache-Control', 'no-store, private');
            }

            return $response;
        });
    })->create();
