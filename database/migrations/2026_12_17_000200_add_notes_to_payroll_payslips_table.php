<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_payslips', function (Blueprint $table): void {
            $table->text('notes')->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_payslips', function (Blueprint $table): void {
            $table->dropColumn('notes');
        });
    }
};
