<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class EnsureAttendanceAppEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('attendance_app.enabled', false)) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'error' => [
                        'code' => 'TEMPORARILY_UNAVAILABLE',
                        'message' => 'QR Attendance is not currently enabled.',
                    ],
                    'request_id' => (string) ($request->header('X-Request-Id') ?: Str::uuid()),
                ], 503);
            }

            abort(503, 'QR Attendance is not currently enabled.');
        }

        return $next($request);
    }
}
