<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class VerifySessionPassword
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()) {
            return $next($request);
        }
        $guard = Auth::guard();
        // A real session login always has the guard's session key. This also
        // allows Laravel's actingAs() test helper, which sets the guard directly.
        if ($request->user()->is_suspended || $request->session()->has($guard->getName())) {
            $stored = $request->session()->get('auth_password_hash');
            if ($request->user()->is_suspended || (int) $request->session()->get('auth_session_version', 0) !== $request->user()->session_version || ! is_string($stored) || ! hash_equals($request->user()->getAuthPassword(), $stored)) {
                $guard->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return response()->json(['message' => '로그인 세션이 만료되었습니다. 다시 로그인해 주세요.', 'csrf_token' => $request->session()->token()], 401);
            }
        }

        return $next($request);
    }
}
