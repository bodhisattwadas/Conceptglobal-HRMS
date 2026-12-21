<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeadersMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set(
            'Permissions-Policy',
            $this->allowsCamera($request)
                ? 'camera=(self), microphone=(), geolocation=()'
                : 'camera=(), microphone=(), geolocation=()'
        );

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function allowsCamera(Request $request): bool
    {
        $prefix = trim((string) config('attendance_app.path_prefix', 'attendance-app'), '/');

        if ($prefix !== '' && ($request->is($prefix) || $request->is($prefix.'/*'))) {
            return true;
        }

        $subdomain = config('attendance_app.subdomain');

        return is_string($subdomain)
            && $subdomain !== ''
            && strcasecmp($request->getHost(), $subdomain) === 0;
    }
}
