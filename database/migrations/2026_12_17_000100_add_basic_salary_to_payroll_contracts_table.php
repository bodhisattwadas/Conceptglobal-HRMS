<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_contracts', function (Blueprint $table): void {
            $table->decimal('basic_salary', 15, 2)->nullable()->after('salary_structure_type');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_contracts', function (Blueprint $table): void {
            $table->dropColumn('basic_salary');
        });
    }
};
