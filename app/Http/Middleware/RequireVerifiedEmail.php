<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireVerifiedEmail
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->email_verification_required && ! $user->hasVerifiedEmail()) {
            return response()->json(['message' => '이메일 인증이 필요합니다.', 'code' => 'email_verification_required'], 403);
        }
        return $next($request);
    }
}
