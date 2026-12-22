<?php

use App\Exceptions\AttendanceAppException;
use App\Http\Middleware\EnsureAccessLevel;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\SecurityHeadersMiddleware;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeadersMiddleware::class);

        $middleware->alias([
            'access' => EnsureAccessLevel::class,
            'password.changed' => EnsurePasswordChanged::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (AttendanceAppException $e, Request $request) {
            if ($request->is('api/attendance-app/*') || $request->expectsJson()) {
                $error = [
                    'code' => $e->errorCode,
                    'message' => $e->getMessage(),
                ];

                if ($e->meta !== []) {
                    $error['meta'] = $e->meta;
                }

                return response()->json([
                    'error' => $error,
                    'request_id' => (string) ($request->header('X-Request-Id') ?: Str::uuid()),
                ], $e->status, [
                    'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }

            return null;
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/attendance-app/*')) {
                return response()->json([
                    'error' => [
                        'code' => 'AUTH_REQUIRED',
                        'message' => 'Authentication required. Please sign in again.',
                    ],
                    'request_id' => (string) ($request->header('X-Request-Id') ?: Str::uuid()),
                ], 401, ['Cache-Control' => 'no-store']);
            }

            return null;
        });

        $exceptions->render(function (TooManyRequestsHttpException $e, Request $request) {
            if ($request->is('api/attendance-app/*')) {
                return response()->json([
                    'error' => [
                        'code' => 'RATE_LIMITED',
                        'message' => 'Too many requests. Please wait a moment and try again.',
                    ],
                    'request_id' => (string) ($request->header('X-Request-Id') ?: Str::uuid()),
                ], 429, array_merge($e->getHeaders(), ['Cache-Control' => 'no-store']));
            }

            return null;
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/attendance-app/*')) {
                $firstMessage = collect($e->errors())->flatten()->first() ?? 'Validation failed.';

                return response()->json([
                    'error' => [
                        'code' => 'VALIDATION_ERROR',
                        'message' => (string) $firstMessage,
                        'fields' => $e->errors(),
                    ],
                    'request_id' => (string) ($request->header('X-Request-Id') ?: Str::uuid()),
                ], 422, ['Cache-Control' => 'no-store']);
            }

            return null;
        });
    })->create();
