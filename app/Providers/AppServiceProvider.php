<?php

namespace App\Providers;

use App\Models\AttendanceCapture;
use App\Models\AttendanceSession;
use App\Models\AttendanceStation;
use App\Policies\AttendanceCapturePolicy;
use App\Policies\AttendanceSessionPolicy;
use App\Policies\AttendanceStationPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (app()->isProduction()) {
            URL::forceScheme('https');
        }

        RateLimiter::for('login', function (Request $request): Limit {
            $email = strtolower((string) $request->input('email'));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        RateLimiter::for('desktop-login', function (Request $request): Limit {
            $email = strtolower((string) $request->input('email'));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        RateLimiter::for('desktop-api', function (Request $request): Limit {
            $token = $request->bearerToken();
            $key = $token ? hash('sha256', $token) : (string) $request->ip();

            return Limit::perMinute(60)->by($key);
        });

        Gate::policy(AttendanceStation::class, AttendanceStationPolicy::class);
        Gate::policy(AttendanceSession::class, AttendanceSessionPolicy::class);
        Gate::policy(AttendanceCapture::class, AttendanceCapturePolicy::class);

        RateLimiter::for('attendance-app-login', function (Request $request): Limit {
            $email = strtolower((string) $request->input('email'));

            return Limit::perMinute((int) config('attendance_app.rate_limits.login', 10))
                ->by($email.'|'.$request->ip());
        });

        RateLimiter::for('attendance-app-scan', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute((int) config('attendance_app.rate_limits.scan', 30))
                ->by('scan|'.$key);
        });

        RateLimiter::for('attendance-app-submit', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute((int) config('attendance_app.rate_limits.submit', 20))
                ->by('submit|'.$key);
        });

        RateLimiter::for('attendance-app-poll', function (Request $request): Limit {
            $stationSession = (string) $request->route('session', 'none');
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute((int) config('attendance_app.rate_limits.poll', 120))
                ->by('poll|'.$key.'|'.$stationSession);
        });

        RateLimiter::for('attendance-app-admin', function (Request $request): Limit {
            $key = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return Limit::perMinute((int) config('attendance_app.rate_limits.admin', 60))
                ->by('admin|'.$key);
        });
    }
}
