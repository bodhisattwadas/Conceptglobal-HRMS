<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_salary_rules', function (Blueprint $table): void {
            $table->string('component_type', 40)->default('earning')->after('amount_type');
            $table->string('calculation_type', 40)->default('fixed')->after('component_type');
            $table->decimal('fixed_amount', 15, 2)->default(0)->after('calculation_type');
            $table->decimal('percentage', 8, 4)->default(0)->after('fixed_amount');
            $table->string('base_rule_code', 40)->nullable()->after('percentage');
            $table->boolean('show_in_ytd')->default(true)->after('appears_on_payslip');
            $table->boolean('show_in_ctc')->default(false)->after('show_in_ytd');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_salary_rules', function (Blueprint $table): void {
            $table->dropColumn([
                'component_type',
                'calculation_type',
                'fixed_amount',
                'percentage',
                'base_rule_code',
                'show_in_ytd',
                'show_in_ctc',
            ]);
        });
    }
};
