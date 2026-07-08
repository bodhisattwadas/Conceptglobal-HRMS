<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_loan_installments', function (Blueprint $table): void {
            $table->string('payment_method', 40)->nullable()->after('paid_date');
            $table->string('payment_reference', 120)->nullable()->after('payment_method');
            $table->text('repayment_notes')->nullable()->after('payment_reference');
            $table->timestamp('repaid_at')->nullable()->after('repayment_notes');
            $table->string('repaid_by', 120)->nullable()->after('repaid_at');
            $table->string('repaid_ip', 64)->nullable()->after('repaid_by');
        });
    }

    public function down(): void
    {
        Schema::table('employee_loan_installments', function (Blueprint $table): void {
            $table->dropColumn([
                'payment_method',
                'payment_reference',
                'repayment_notes',
                'repaid_at',
                'repaid_by',
                'repaid_ip',
            ]);
        });
    }
};
