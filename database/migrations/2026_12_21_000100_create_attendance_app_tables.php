<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_stations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->string('code', 40)->nullable();
            $table->string('location_label', 160)->nullable();
            $table->boolean('is_active')->default(true);
            $table->json('allowed_modes')->nullable();
            $table->unsignedBigInteger('current_session_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'code'], 'attendance_stations_company_code_unique');
            $table->index(['company_id', 'is_active'], 'attendance_stations_company_active_index');
        });

        Schema::create('attendance_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('station_id')->constrained('attendance_stations')->restrictOnDelete();
            $table->foreignId('initiated_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 30)->default('active');
            $table->string('punch_mode', 20);
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('last_activity_at');
            $table->unsignedBigInteger('current_qr_token_id')->nullable()->index();
            $table->unsignedInteger('sequence')->default(0);
            $table->foreignId('stopped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stop_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['station_id', 'status'], 'attendance_sessions_station_status_index');
            $table->index('started_at', 'attendance_sessions_started_at_index');
        });

        Schema::create('attendance_qr_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('session_id')->constrained('attendance_sessions')->cascadeOnDelete();
            $table->char('token_digest', 64)->unique('attendance_qr_tokens_digest_unique');
            $table->text('encrypted_display_token')->nullable();
            $table->unsignedInteger('sequence');
            $table->string('state', 20)->default('issued');
            $table->dateTime('issued_at');
            $table->dateTime('expires_at');
            $table->dateTime('consumed_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('consumed_by_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamps();

            $table->unique(['session_id', 'sequence'], 'attendance_qr_tokens_session_seq_unique');
            $table->index(['session_id', 'state', 'expires_at'], 'attendance_qr_tokens_session_state_exp_index');
        });

        Schema::create('attendance_capture_sessions', function (Blueprint $table): void {
            $table->id();
            $table->char('scan_id', 36)->unique('acs_scan_id_unique');
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('station_id')->constrained('attendance_stations')->restrictOnDelete();
            $table->foreignId('session_id')->constrained('attendance_sessions')->restrictOnDelete();
            $table->foreignId('qr_token_id')->unique('acs_qr_token_unique')->constrained('attendance_qr_tokens')->restrictOnDelete();
            $table->char('grant_digest', 64)->unique('acs_grant_digest_unique');
            $table->text('encrypted_replay_grant')->nullable();
            $table->string('scan_request_id', 100);
            $table->char('payload_fingerprint', 64);
            $table->string('punch_mode', 20);
            $table->string('status', 20)->default('issued');
            $table->dateTime('accepted_at');
            $table->dateTime('expires_at');
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('attendance_record_id')->nullable()->constrained('attendance_records')->nullOnDelete();
            $table->timestamps();

            $table->unique(['employee_id', 'scan_request_id'], 'acs_employee_scan_req_unique');
            $table->index(['employee_id', 'status', 'expires_at'], 'acs_employee_status_exp_index');
            $table->index(['session_id', 'status'], 'acs_session_status_index');
        });

        Schema::create('attendance_captures', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('capture_session_id')->unique('ac_capture_session_unique')->constrained('attendance_capture_sessions')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('attendance_record_id')->constrained('attendance_records')->restrictOnDelete();
            $table->string('punch_type', 20);
            $table->string('storage_disk', 40);
            $table->string('storage_key', 255)->unique('ac_storage_key_unique');
            $table->char('sha256', 64);
            $table->string('mime', 50);
            $table->unsignedInteger('bytes');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->dateTime('uploaded_at');
            $table->dateTime('retain_until');
            $table->dateTime('purged_at')->nullable();
            $table->string('capture_request_key', 100);
            $table->char('request_fingerprint', 64);
            $table->timestamps();

            $table->unique(['attendance_record_id', 'punch_type'], 'ac_record_punch_unique');
            $table->unique(['employee_id', 'capture_request_key'], 'ac_employee_req_key_unique');
            $table->index(['employee_id', 'uploaded_at'], 'ac_employee_uploaded_index');
            $table->index(['retain_until', 'purged_at'], 'ac_retain_purged_index');
        });

        Schema::create('attendance_app_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('device_name', 120);
            $table->char('token_digest', 64)->unique('aat_token_digest_unique');
            $table->json('abilities')->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at'], 'aat_user_revoked_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_app_tokens');
        Schema::dropIfExists('attendance_captures');
        Schema::dropIfExists('attendance_capture_sessions');
        Schema::dropIfExists('attendance_qr_tokens');
        Schema::dropIfExists('attendance_sessions');
        Schema::dropIfExists('attendance_stations');
    }
};
