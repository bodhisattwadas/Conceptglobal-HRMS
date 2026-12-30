<?php

namespace App\Http\Controllers\AttendanceApp;

use App\Models\AttendanceAppToken;
use App\Models\User;
use App\Services\AttendanceApp\AttendanceReadService;
use App\Services\AttendanceApp\QrTokenService;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends BaseAttendanceApiController
{
    public function __construct(
        private readonly AttendanceReadService $readService,
        private readonly QrTokenService $qrTokens,
        private readonly AuditLogger $audit,
    ) {}

    public function health(): JsonResponse
    {
        return $this->jsonNoStore([
            'status' => 'ok',
            'enabled' => (bool) config('attendance_app.enabled', false),
            'server_time' => Carbon::now('UTC')->toIso8601String(),
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['nullable', 'boolean'],
        ]);

        $credentials = [
            'email' => $validated['email'],
            'password' => $validated['password'],
        ];
        $remember = (bool) ($validated['remember'] ?? false);

        if (! Auth::attempt($credentials, $remember)) {
            return $this->errorResponse($request, 'AUTH_REQUIRED', 'Invalid email or password.', 401);
        }

        $user = $request->user()?->loadMissing('employee');
        if (! $user) {
            return $this->errorResponse($request, 'AUTH_REQUIRED', 'Authentication failed.', 401);
        }

        if ($user->employee !== null && ! $user->employee->is_active) {
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return $this->errorResponse(
                $request,
                'EMPLOYEE_INACTIVE',
                'Your employee account is inactive or archived. Please contact HR.',
                403
            );
        }

        if ($user->requiresPasswordReset()) {
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return $this->errorResponse(
                $request,
                'PASSWORD_RESET_REQUIRED',
                'Password reset required. Please sign in to the web portal and set a new password.',
                403
            );
        }

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $this->audit->log('attendance_app.login', $user, null, [
            'access_level' => $user->access_level,
        ], $request);

        return $this->jsonNoStore([
            'profile' => $this->readService->profile($user),
            'csrf_token' => csrf_token(),
        ]);
    }

    public function nativeLogin(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['required', 'string', 'max:120'],
        ]);

        $user = User::query()->with('employee')->where('email', $credentials['email'])->first();
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return $this->errorResponse($request, 'AUTH_REQUIRED', 'Invalid email or password.', 401);
        }

        if ($user->employee !== null && ! $user->employee->is_active) {
            return $this->errorResponse(
                $request,
                'EMPLOYEE_INACTIVE',
                'Your employee account is inactive or archived. Please contact HR.',
                403
            );
        }

        if ($user->requiresPasswordReset()) {
            return $this->errorResponse(
                $request,
                'PASSWORD_RESET_REQUIRED',
                'Password reset required. Please sign in to the web portal and set a new password.',
                403
            );
        }

        $now = Carbon::now();
        $ttlDays = max(1, (int) config('attendance_app.native_token_ttl_days', 14));
        $plainToken = $this->qrTokens->generateOpaqueSecret().$this->qrTokens->generateOpaqueSecret();

        $token = AttendanceAppToken::create([
            'user_id' => $user->id,
            'device_name' => trim($credentials['device_name']),
            'token_digest' => hash('sha256', $plainToken),
            'abilities' => ['attendance-app'],
            'last_used_at' => $now,
            'expires_at' => $now->copy()->addDays($ttlDays),
        ]);

        $this->audit->log('attendance_app.native_login', $user, null, [
            'device_name' => $token->device_name,
            'token_id' => $token->id,
        ], $request);

        return $this->jsonNoStore([
            'token_type' => 'Bearer',
            'access_token' => $plainToken,
            'expires_at' => $token->expires_at->copy()->utc()->toIso8601String(),
            'profile' => $this->readService->profile($user),
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->errorResponse($request, 'AUTH_REQUIRED', 'Authentication required.', 401);
        }

        return $this->jsonNoStore([
            'profile' => $this->readService->profile($user),
            'csrf_token' => $request->hasSession() ? csrf_token() : null,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $nativeToken = $request->attributes->get('attendance_app_token');

        if ($nativeToken instanceof AttendanceAppToken) {
            $nativeToken->forceFill(['revoked_at' => Carbon::now()])->save();

            if ($user) {
                $this->audit->log('attendance_app.native_logout', $user, null, [
                    'token_id' => $nativeToken->id,
                ], $request);
            }

            return $this->jsonNoStore(['message' => 'Logged out.']);
        }

        if ($user) {
            $this->audit->log('attendance_app.logout', $user, null, [], $request);
        }

        Auth::logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return $this->jsonNoStore([
            'message' => 'Logged out.',
            'csrf_token' => $request->hasSession() ? csrf_token() : null,
        ]);
    }
}
