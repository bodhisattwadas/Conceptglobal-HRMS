<?php

namespace App\Http\Controllers\AttendanceApp;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

abstract class BaseAttendanceApiController extends Controller
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function jsonNoStore(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status, [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    protected function errorResponse(
        Request $request,
        string $code,
        string $message,
        int $status,
        array $meta = [],
    ): JsonResponse {
        $error = [
            'code' => $code,
            'message' => $message,
        ];

        if ($meta !== []) {
            $error['meta'] = $meta;
        }

        return $this->jsonNoStore([
            'error' => $error,
            'request_id' => (string) ($request->header('X-Request-Id') ?: Str::uuid()),
        ], $status);
    }
}
