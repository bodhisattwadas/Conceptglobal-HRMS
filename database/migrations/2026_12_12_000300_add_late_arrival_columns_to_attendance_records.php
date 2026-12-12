<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->string('work_mode', 20)->default('office')->after('source');
            $table->boolean('is_late')->default(false)->after('work_mode');
            $table->unsignedInteger('late_minutes')->default(0)->after('is_late');
            $table->string('arrival_status', 20)->default('on_time')->after('late_minutes');

            $table->index(['employee_id', 'attendance_date', 'is_late'], 'attendance_records_employee_date_late_index');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table): void {
            $table->dropIndex('attendance_records_employee_date_late_index');
            $table->dropColumn([
                'work_mode',
                'is_late',
                'late_minutes',
                'arrival_status',
            ]);
        });
    }
};
