<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_payslips', function (Blueprint $table): void {
            $table->decimal('gross_earnings', 15, 2)->default(0)->after('status');
            $table->decimal('total_deductions', 15, 2)->default(0)->after('gross_earnings');
            $table->decimal('net_pay', 15, 2)->default(0)->after('total_deductions');
            $table->decimal('employer_contribution', 15, 2)->default(0)->after('net_pay');
            $table->decimal('total_ctc', 15, 2)->default(0)->after('employer_contribution');
            $table->json('calculation_snapshot')->nullable()->after('total_ctc');
            $table->timestamp('calculated_at')->nullable()->after('calculation_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_payslips', function (Blueprint $table): void {
            $table->dropColumn([
                'gross_earnings',
                'total_deductions',
                'net_pay',
                'employer_contribution',
                'total_ctc',
                'calculation_snapshot',
                'calculated_at',
            ]);
        });
    }
};
