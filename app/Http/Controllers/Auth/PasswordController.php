<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class PasswordController extends Controller
{
    public function edit(Request $request): View
    {
        $user = $request->user();

        return view('auth.change-password', [
            'mustChangePassword' => $user?->requiresPasswordReset() ?? false,
            'formAction' => $request->routeIs('employee.password.*')
                ? route('employee.password.update')
                : route('account.password.update'),
            'cancelUrl' => $user?->isSuperAdmin() ? route('dashboard') : route('employee.dashboard'),
        ]);
    }

    public function update(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => [
                'required',
                'string',
                Password::min(8)->mixedCase()->numbers()->symbols(),
                'confirmed',
                'different:current_password',
            ],
        ]);

        $user = $request->user();
        $wasForced = $user->requiresPasswordReset();

        $user->forceFill([
            'password' => Hash::make($validated['password']),
            'must_change_password' => false,
            'password_changed_at' => now(),
        ])->save();

        $auditLogger->log(
            'password.changed',
            $user,
            null,
            [
                'password_updated_at' => now()->toDateTimeString(),
                'forced_reset' => $wasForced,
            ],
            $request
        );

        $sessionTable = config('session.table', 'sessions');
        if (Schema::hasTable($sessionTable)) {
            DB::table($sessionTable)
                ->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        if ($wasForced && $user->isEmployee()) {
            return redirect()
                ->route('employee.dashboard')
                ->with('status', 'Password updated successfully. You now have full access to your portal.');
        }

        return back()->with('status', 'Password updated successfully.');
    }
}
