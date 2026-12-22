<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccessLevel
{
    public function handle(Request $request, Closure $next, string ...$levels): Response
    {
        $user = $request->user();

        if (! $user) {
            abort(403, 'You do not have permission to access this page.');
        }

        if (in_array($user->access_level, $levels, true)) {
            return $next($request);
        }

        abort(403, 'You do not have permission to access this page.');
    }
}
