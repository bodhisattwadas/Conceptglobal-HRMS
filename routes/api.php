<?php

use App\Http\Controllers\Api\DesktopTimesheetController;
use App\Http\Controllers\AttendanceApp\AdminAttendanceController;
use App\Http\Controllers\AttendanceApp\AuthController as AttendanceAppAuthController;
use App\Http\Controllers\AttendanceApp\EmployeeCaptureController;
use App\Http\Controllers\AttendanceApp\StationController;
use App\Http\Middleware\AuthenticateAttendanceAppToken;
use App\Http\Middleware\EnsureActiveEmployee;
use App\Http\Middleware\EnsureAttendanceAppEnabled;
use App\Http\Middleware\EnsurePasswordChanged;
use Illuminate\Support\Facades\Route;

Route::prefix('desktop')->name('api.desktop.')->group(function (): void {
    Route::post('/login', [DesktopTimesheetController::class, 'login'])
        ->middleware('throttle:desktop-login')
        ->name('login');

    Route::middleware('throttle:desktop-api')->group(function (): void {
        Route::get('/me', [DesktopTimesheetController::class, 'me'])->name('me');
        Route::get('/bootstrap', [DesktopTimesheetController::class, 'bootstrap'])->name('bootstrap');
        Route::get('/timesheets', [DesktopTimesheetController::class, 'timesheets'])->name('timesheets.index');
        Route::post('/timesheets', [DesktopTimesheetController::class, 'storeTimesheet'])->name('timesheets.store');
        Route::delete('/timesheets/{timesheet}', [DesktopTimesheetController::class, 'deleteTimesheet'])->name('timesheets.destroy');
        Route::post('/logout', [DesktopTimesheetController::class, 'logout'])->name('logout');
    });
});

// Stateless Bearer-token API for native Capacitor Android/iOS builds (strictly separate from desktop timesheet token)
Route::prefix('attendance-app/v1/native')->name('api.attendance-app.native.')->group(function (): void {
    Route::get('/health', [AttendanceAppAuthController::class, 'health'])->name('health');

    Route::middleware([EnsureAttendanceAppEnabled::class])->group(function (): void {
        Route::post('/login', [AttendanceAppAuthController::class, 'nativeLogin'])
            ->middleware('throttle:attendance-app-login')
            ->name('login');

        Route::middleware([AuthenticateAttendanceAppToken::class, EnsureActiveEmployee::class, EnsurePasswordChanged::class, 'access:employee,super_admin'])->group(function (): void {
            Route::get('/profile', [AttendanceAppAuthController::class, 'profile'])->name('profile');
            Route::post('/logout', [AttendanceAppAuthController::class, 'logout'])->name('logout');

            Route::post('/scan', [EmployeeCaptureController::class, 'scan'])
                ->middleware('throttle:attendance-app-scan')
                ->name('scan');
            Route::get('/captures/{scanId}/status', [EmployeeCaptureController::class, 'status'])
                ->whereUuid('scanId')
                ->name('captures.status');
            Route::post('/captures/{scanId}/cancel', [EmployeeCaptureController::class, 'cancel'])
                ->whereUuid('scanId')
                ->name('captures.cancel');
            Route::post('/captures/{scanId}/submit', [EmployeeCaptureController::class, 'submit'])
                ->whereUuid('scanId')
                ->middleware('throttle:attendance-app-submit')
                ->name('captures.submit');
            Route::get('/attendance/history', [EmployeeCaptureController::class, 'history'])
                ->name('attendance.history');

            Route::middleware(['access:super_admin', 'throttle:attendance-app-admin'])->group(function (): void {
                Route::get('/stations', [StationController::class, 'index'])->name('stations.index');
                Route::post('/stations', [StationController::class, 'store'])->name('stations.store');
                Route::patch('/stations/{station}', [StationController::class, 'update'])
                    ->whereNumber('station')
                    ->name('stations.update');
                Route::post('/stations/{station}/sessions', [StationController::class, 'startSession'])
                    ->whereNumber('station')
                    ->name('stations.sessions.store');
                Route::post('/sessions/{session}/stop', [StationController::class, 'stopSession'])
                    ->whereNumber('session')
                    ->name('sessions.stop');
                Route::post('/sessions/{session}/revoke', [StationController::class, 'revokeSession'])
                    ->whereNumber('session')
                    ->name('sessions.revoke');
                Route::get('/sessions/{session}/summary', [StationController::class, 'summary'])
                    ->whereNumber('session')
                    ->name('sessions.summary');
                Route::get('/sessions', [StationController::class, 'sessions'])->name('sessions.index');
                Route::get('/sessions/{session}/scans', [StationController::class, 'scans'])
                    ->whereNumber('session')
                    ->name('sessions.scans');
                Route::post('/sessions/{session}/captures/{scanId}/submit', [StationController::class, 'submitCapture'])
                    ->whereNumber('session')
                    ->whereUuid('scanId')
                    ->name('sessions.captures.submit');
                Route::post('/sessions/{session}/captures/{scanId}/cancel', [StationController::class, 'cancelCapture'])
                    ->whereNumber('session')
                    ->whereUuid('scanId')
                    ->name('sessions.captures.cancel');
                Route::get('/admin/summary', [StationController::class, 'todaySummary'])->name('admin.summary');
                Route::get('/admin/attendance', [AdminAttendanceController::class, 'index'])
                    ->name('admin.attendance');
                Route::patch('/admin/attendance/{record}', [AdminAttendanceController::class, 'update'])
                    ->whereNumber('record')
                    ->name('admin.attendance.update');
                Route::delete('/admin/attendance/{record}', [AdminAttendanceController::class, 'destroy'])
                    ->whereNumber('record')
                    ->name('admin.attendance.destroy');
                Route::get('/admin/captures/{capture}/photo', [AdminAttendanceController::class, 'photo'])
                    ->whereNumber('capture')
                    ->name('admin.captures.photo');
            });

            Route::middleware(['access:super_admin', 'throttle:attendance-app-poll'])->group(function (): void {
                Route::get('/sessions/{session}/current-qr', [StationController::class, 'currentQr'])
                    ->whereNumber('session')
                    ->name('sessions.current-qr');
                Route::post('/sessions/{session}/refresh', [StationController::class, 'refreshQr'])
                    ->whereNumber('session')
                    ->name('sessions.refresh');
            });
        });
    });
});
