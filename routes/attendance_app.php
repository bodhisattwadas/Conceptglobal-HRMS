<?php

use App\Http\Controllers\AttendanceApp\AdminAttendanceController;
use App\Http\Controllers\AttendanceApp\AuthController;
use App\Http\Controllers\AttendanceApp\EmployeeCaptureController;
use App\Http\Controllers\AttendanceApp\SpaController;
use App\Http\Controllers\AttendanceApp\StationController;
use App\Http\Middleware\EnsureActiveEmployee;
use App\Http\Middleware\EnsureAttendanceAppEnabled;
use App\Http\Middleware\EnsurePasswordChanged;
use Illuminate\Support\Facades\Route;

Route::prefix('api/attendance-app/v1')->name('attendance-app.api.')->group(function (): void {
    Route::get('/health', [AuthController::class, 'health'])->name('health');

    Route::middleware([EnsureAttendanceAppEnabled::class])->group(function (): void {
        Route::post('/login', [AuthController::class, 'login'])
            ->middleware('throttle:attendance-app-login')
            ->name('login');

        Route::middleware(['auth', EnsureActiveEmployee::class, EnsurePasswordChanged::class, 'access:employee,super_admin'])->group(function (): void {
            Route::get('/profile', [AuthController::class, 'profile'])->name('profile');
            Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

            // Employee QR scan & live selfie capture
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

            // Admin station, session, capture & summary endpoints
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

            // High-frequency QR display polling & expiry refresh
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

$pathPrefix = trim((string) config('attendance_app.path_prefix', 'attendance-app'), '/');
if ($pathPrefix !== '') {
    Route::middleware([EnsureAttendanceAppEnabled::class])->group(function () use ($pathPrefix): void {
        Route::get('/'.$pathPrefix, SpaController::class)->name('attendance-app.spa');
        Route::get('/'.$pathPrefix.'/{any}', SpaController::class)
            ->where('any', '^(?!assets/|icons/|manifest\.webmanifest|sw\.js).*$')
            ->name('attendance-app.spa.fallback');
    });
}
