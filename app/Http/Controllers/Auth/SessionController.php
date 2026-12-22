<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SessionController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            throw ValidationException::withMessages([
                'email' => 'Invalid email or password.',
            ]);
        }

        $user = $request->user()->loadMissing('employee');
        if (! $user->hasValidAccessLevel()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => 'Your account is not configured for portal access. Please contact HR.',
            ]);
        }

        if ($user->employee !== null && ! $user->employee->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw ValidationException::withMessages([
                'email' => 'Your employee account is inactive or archived. Please contact HR.',
            ]);
        }

        $request->session()->regenerate();

        if ($user->requiresPasswordReset()) {
            return redirect()
                ->route('employee.password.edit')
                ->with('warning', 'Your administrator set a temporary password. You must set a new password meeting all security requirements before continuing.');
        }

        return redirect()->intended($request->user()->isSuperAdmin() ? route('dashboard') : route('employee.dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
