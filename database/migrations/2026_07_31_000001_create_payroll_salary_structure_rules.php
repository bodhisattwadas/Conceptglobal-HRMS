<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payroll_salary_structure_rules')) {
            return;
        }

        Schema::create('payroll_salary_structure_rules', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('payroll_salary_structure_id');
            $table->unsignedBigInteger('payroll_salary_rule_id');
            $table->string('calculation_type', 40)->default('fixed');
            $table->decimal('fixed_amount', 15, 2)->default(0);
            $table->decimal('percentage', 8, 4)->default(0);
            $table->string('base_rule_code', 40)->nullable();
            $table->integer('sequence')->default(10);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['payroll_salary_structure_id', 'payroll_salary_rule_id'], 'payroll_structure_rule_unique');
            $table->foreign('payroll_salary_structure_id', 'pssr_structure_fk')->references('id')->on('payroll_salary_structures')->cascadeOnDelete();
            $table->foreign('payroll_salary_rule_id', 'pssr_rule_fk')->references('id')->on('payroll_salary_rules')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_salary_structure_rules');
    }
};

