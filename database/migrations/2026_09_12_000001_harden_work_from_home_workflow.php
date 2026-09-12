<?php

use App\Models\LeaveType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_types', function (Blueprint $table): void {
            $table->string('code', 50)->nullable()->after('id');
            $table->unique('code');
        });

        $workFromHomeIds = DB::table('leave_types')->where('name', 'Work From Home')->orderBy('id')->pluck('id');
        $canonicalId = $workFromHomeIds->first();
        if ($canonicalId) {
            $duplicateIds = $workFromHomeIds->slice(1)->values();
            if ($duplicateIds->isNotEmpty()) {
                DB::table('leave_requests')->whereIn('leave_type_id', $duplicateIds)->update(['leave_type_id' => $canonicalId]);
                DB::table('leave_types')->whereIn('id', $duplicateIds)->delete();
            }
            DB::table('leave_types')->where('id', $canonicalId)->update(['code' => LeaveType::WORK_FROM_HOME_CODE]);
        }

        Schema::create('work_from_home_status_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('leave_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->text('reason')->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->timestamps();
            $table->index(['leave_request_id', 'created_at']);
        });

        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->index(['leave_type_id', 'status', 'from_date'], 'leave_requests_wfh_reporting_index');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table): void {
            $table->dropIndex('leave_requests_wfh_reporting_index');
        });
        Schema::dropIfExists('work_from_home_status_logs');
        Schema::table('leave_types', function (Blueprint $table): void {
            $table->dropUnique(['code']);
            $table->dropColumn('code');
        });
    }
};
