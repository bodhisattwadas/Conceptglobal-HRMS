<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->string('wfh_tier', 30)->nullable()->after('status');
            $table->json('requested_dates')->nullable()->after('wfh_tier');
            $table->foreignId('intimated_to_employee_id')->nullable()->after('requested_dates')->constrained('employees')->nullOnDelete();
            $table->timestamp('intimated_at')->nullable()->after('intimated_to_employee_id');
        });

        Schema::create('work_from_home_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('leave_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('wfh_date');
            $table->string('billing_month', 7);
            $table->string('tier', 30);
            $table->string('status', 30);
            $table->foreignId('sr_manager_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'billing_month', 'status']);
            $table->index(['employee_id', 'wfh_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_from_home_days');

        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('intimated_to_employee_id');
            $table->dropColumn([
                'wfh_tier',
                'requested_dates',
                'intimated_at',
            ]);
        });
    }
};
