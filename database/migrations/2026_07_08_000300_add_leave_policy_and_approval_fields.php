<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_settings', function (Blueprint $table): void {
            $table->decimal('annual_leave_days', 8, 2)->default(12)->after('leave_reminder_days_before');
            $table->boolean('approval_required')->default(true)->after('annual_leave_days');
        });

        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->timestamp('requested_at')->nullable()->after('status');
            $table->timestamp('approved_at')->nullable()->after('requested_at');
            $table->string('approved_by', 120)->nullable()->after('approved_at');
            $table->string('approved_ip', 64)->nullable()->after('approved_by');
            $table->timestamp('refused_at')->nullable()->after('approved_ip');
            $table->string('refused_by', 120)->nullable()->after('refused_at');
            $table->string('refused_ip', 64)->nullable()->after('refused_by');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->dropColumn([
                'requested_at',
                'approved_at',
                'approved_by',
                'approved_ip',
                'refused_at',
                'refused_by',
                'refused_ip',
            ]);
        });

        Schema::table('leave_settings', function (Blueprint $table): void {
            $table->dropColumn(['annual_leave_days', 'approval_required']);
        });
    }
};
