<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->requiresPasswordReset()) {
            return $next($request);
        }

        if ($request->routeIs('employee.password.*', 'account.password.*', 'logout')) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'code' => 'PASSWORD_RESET_REQUIRED',
                'message' => 'Password reset required. Please sign in to the web portal and set a new password.',
            ], 403);
        }

        return redirect()->route('employee.password.edit');
    }
}
