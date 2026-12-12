<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveEmployee
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user()?->loadMissing('employee');

        if ($user && $user->employee !== null && ! $user->employee->is_active) {
            Auth::logout();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Your employee account is inactive or archived. Please contact HR.',
                ], 403);
            }

            return redirect()
                ->route('login')
                ->withErrors(['email' => 'Your employee account is inactive or archived. Please contact HR.']);
        }

        return $next($request);
    }
}
