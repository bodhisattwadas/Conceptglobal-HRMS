<?php

namespace App\Http\Middleware;

use App\Models\AttendanceAppToken;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAttendanceAppToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plain = $request->bearerToken();
        if (! is_string($plain) || strlen($plain) < 32) {
            return $this->unauthorized($request, 'AUTH_REQUIRED', 'Missing or invalid bearer token.');
        }

        $token = AttendanceAppToken::query()
            ->with('user.employee')
            ->where('token_digest', hash('sha256', $plain))
            ->first();

        $now = Carbon::now();
        if ($token === null || $token->revoked_at !== null || $token->user === null) {
            return $this->unauthorized($request, 'AUTH_REQUIRED', 'Invalid or revoked bearer token.');
        }

        if ($now->gte($token->expires_at)) {
            $token->forceFill(['revoked_at' => $now])->save();

            return $this->unauthorized($request, 'SESSION_EXPIRED', 'Token expired. Please sign in again.');
        }

        if ($token->last_used_at === null || $token->last_used_at->lte($now->copy()->subMinutes(5))) {
            $token->forceFill(['last_used_at' => $now])->save();
        }

        Auth::setUser($token->user);
        $request->setUserResolver(fn () => $token->user);
        $request->attributes->set('attendance_app_token', $token);

        return $next($request);
    }

    private function unauthorized(Request $request, string $code, string $message): Response
    {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
            'request_id' => (string) ($request->header('X-Request-Id') ?: Str::uuid()),
        ], 401, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
