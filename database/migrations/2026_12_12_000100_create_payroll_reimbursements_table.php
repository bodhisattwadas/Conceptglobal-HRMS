<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_reimbursements', function (Blueprint $table): void {
            $table->id();
            $table->string('reimbursement_number', 40)->unique();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 180);
            $table->string('category', 80);
            $table->date('expense_date');
            $table->decimal('amount', 15, 2);
            $table->string('currency_code', 10)->default('INR');
            $table->text('description')->nullable();
            $table->string('document_path', 255)->nullable();
            $table->string('document_name', 255)->nullable();
            $table->json('attachments')->nullable();
            $table->string('status', 30)->default('submitted');
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approved_ip', 64)->nullable();
            $table->timestamp('refused_at')->nullable();
            $table->foreignId('refused_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('refusal_reason')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['employee_id', 'status']);
            $table->index(['expense_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_reimbursements');
    }
};
