<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->standardTypes() as $type) {
            DB::table('leave_types')->updateOrInsert(
                ['name' => $type['name']],
                $type + ['updated_at' => now(), 'created_at' => now()]
            );
        }
    }

    public function down(): void
    {
        DB::table('leave_types')
            ->whereIn('name', array_column($this->standardTypes(), 'name'))
            ->delete();
    }

    /**
     * @return array<int, array{name: string, approval: string, color: string, is_paid: bool, default_days: float}>
     */
    private function standardTypes(): array
    {
        return [
            [
                'name' => 'Paid Time Off',
                'approval' => 'By Employee Manager',
                'color' => '#5b7cfa',
                'is_paid' => true,
                'default_days' => 12,
            ],
            [
                'name' => 'Sick Time Off',
                'approval' => 'By Employee Manager',
                'color' => '#ef7d54',
                'is_paid' => true,
                'default_days' => 12,
            ],
            [
                'name' => 'Casual Leave',
                'approval' => 'By Employee Manager',
                'color' => '#2ca58d',
                'is_paid' => true,
                'default_days' => 12,
            ],
            [
                'name' => 'Compensatory Days',
                'approval' => 'By Employee Manager',
                'color' => '#7e57a3',
                'is_paid' => false,
                'default_days' => 0,
            ],
            [
                'name' => 'Unpaid Leave',
                'approval' => 'By Employee Manager and Time Off Officer',
                'color' => '#667085',
                'is_paid' => false,
                'default_days' => 0,
            ],
            [
                'name' => 'Maternity Leave',
                'approval' => 'By Employee Manager and Time Off Officer',
                'color' => '#d946ef',
                'is_paid' => false,
                'default_days' => 0,
            ],
            [
                'name' => 'Paternity Leave',
                'approval' => 'By Employee Manager and Time Off Officer',
                'color' => '#0ea5e9',
                'is_paid' => false,
                'default_days' => 0,
            ],
            [
                'name' => 'Bereavement Leave',
                'approval' => 'By Employee Manager',
                'color' => '#344054',
                'is_paid' => false,
                'default_days' => 0,
            ],
            [
                'name' => 'Work From Home',
                'approval' => 'By Employee Manager',
                'color' => '#f59e0b',
                'is_paid' => false,
                'default_days' => 0,
            ],
        ];
    }
};
