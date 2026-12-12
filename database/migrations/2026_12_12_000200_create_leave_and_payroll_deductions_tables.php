<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_deductions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('deduction_date');
            $table->string('billing_month', 7);
            $table->unsignedSmallInteger('year');
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->decimal('days', 8, 2);
            $table->string('reason', 255);
            $table->string('idempotency_key', 120)->unique();
            $table->timestamps();

            $table->index(['employee_id', 'year']);
            $table->index(['employee_id', 'billing_month']);
        });

        Schema::create('payroll_deductions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->date('deduction_date');
            $table->string('billing_month', 7);
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->decimal('leave_deduction_days', 8, 2)->default(0);
            $table->decimal('salary_debit_days', 8, 2)->default(0);
            $table->decimal('daily_rate', 15, 2)->default(0);
            $table->decimal('amount', 15, 2)->default(0);
            $table->string('currency_code', 10)->default('INR');
            $table->string('status', 30)->default('pending');
            $table->foreignId('payroll_payslip_id')->nullable()->constrained('payroll_payslips')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->string('idempotency_key', 120)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['employee_id', 'billing_month', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_deductions');
        Schema::dropIfExists('leave_deductions');
    }
};
