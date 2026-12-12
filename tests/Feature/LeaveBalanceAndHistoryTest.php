<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LeaveDeduction;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\PayrollPayslip;
use App\Models\User;
use App\Services\LeaveBalanceService;
use App\Services\Payroll\PayslipSnapshotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveBalanceAndHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_leave_tab_displays_current_balance_and_unified_history_with_deductions(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);

        $user = User::factory()->create(['access_level' => 'employee']);
        $employee = Employee::create([
            'user_id' => $user->id,
            'first_name' => 'History',
            'last_name' => 'Owner',
            'email' => 'history-owner@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 10],
        ]);

        $paidType = LeaveType::create(['name' => 'Casual Leave', 'is_paid' => true, 'default_days' => 10]);
        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'is_paid' => false]
        );

        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-07-10',
            'to_date' => '2026-07-11',
            'duration_days' => 2,
            'duration_hours' => 16,
            'description' => 'Family function',
            'status' => 'approved',
        ]);

        // WFH must NOT count as leave availed in Leave tab
        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $wfhType->id,
            'from_date' => '2026-07-15',
            'to_date' => '2026-07-15',
            'duration_days' => 1,
            'duration_hours' => 8,
            'description' => 'WFH entry should stay separate',
            'status' => 'approved',
        ]);

        LeaveDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-05',
            'billing_month' => '2026-08',
            'year' => 2026,
            'source_type' => 'late_arrival',
            'days' => 1,
            'reason' => 'Late arrival leave deduction (2 late days, pair #1 in 2026-08)',
            'idempotency_key' => "late_pair:{$employee->id}:2026-08:1",
        ]);

        LeaveDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-20',
            'billing_month' => '2026-08',
            'year' => 2026,
            'source_type' => 'wfh_excess',
            'days' => 1,
            'reason' => 'Unapproved excess WFH / office absence on 2026-08-20',
            'idempotency_key' => "wfh_excess:{$employee->id}:2026-08-20",
        ]);

        $this->actingAs($user)
            ->get(route('leaves.my', ['year' => 2026]))
            ->assertOk()
            ->assertSee('Current Leave Balance (2026)')
            ->assertSee('Annual Entitlement')
            ->assertSee('10.00')
            ->assertSee('Leaves Availed')
            ->assertSee('2.00')
            ->assertSee('Late / WFH Deductions')
            ->assertSee('Current Balance')
            ->assertSee('6.00')
            ->assertSee('History of Leave Availed')
            ->assertSee('Family function')
            ->assertSee('Late Arrival Deduction')
            ->assertSee('Excess WFH Deduction')
            ->assertDontSee('WFH entry should stay separate');
    }

    public function test_employee_scoping_on_leave_requests_and_admin_only_approval_actions(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);
        $paidType = LeaveType::create(['name' => 'Paid Leave', 'is_paid' => true, 'default_days' => 12]);

        $emp1User = User::factory()->create(['access_level' => 'employee']);
        $emp1 = Employee::create([
            'user_id' => $emp1User->id,
            'first_name' => 'Own',
            'last_name' => 'Requester',
            'email' => 'own-req@example.test',
            'is_active' => true,
        ]);

        $emp2User = User::factory()->create(['access_level' => 'employee']);
        $emp2 = Employee::create([
            'user_id' => $emp2User->id,
            'first_name' => 'Other',
            'last_name' => 'Requester',
            'email' => 'other-req@example.test',
            'is_active' => true,
        ]);

        $otherLeave = LeaveRequest::create([
            'employee_id' => $emp2->id,
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-08-05',
            'to_date' => '2026-08-05',
            'duration_days' => 1,
            'duration_hours' => 8,
            'description' => 'Private medical reason',
            'status' => 'to_approve',
        ]);

        $this->actingAs($emp1User);

        // Employee can submit own request (spoofed employee_id is overridden to own employee)
        $resp = $this->post(route('leaves.requests.store'), [
            'employee_id' => $emp2->id,
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-11',
            'description' => 'Own leave entry',
        ]);

        $ownLeave = LeaveRequest::where('employee_id', $emp1->id)->firstOrFail();
        $resp->assertRedirect(route('leaves.requests.show', $ownLeave));

        // Scoped list only shows own request and omits admin approval action buttons
        $this->get(route('leaves.requests', ['year' => 2026]))
            ->assertOk()
            ->assertSee('Own Requester')
            ->assertSee('10/08/2026 - 11/08/2026')
            ->assertDontSee('Other Requester')
            ->assertDontSee('>Approve</button>', false)
            ->assertDontSee('>Refuse</button>', false);

        // Cannot view other employee's request or trigger admin approval routes
        $this->get(route('leaves.requests.show', $otherLeave))->assertForbidden();
        $this->patch(route('leaves.approvals.approve', $ownLeave))->assertForbidden();
        $this->patch(route('leaves.approvals.refuse', $ownLeave))->assertForbidden();
        $this->patch(route('leaves.approvals.draft', $ownLeave))->assertForbidden();
    }

    public function test_leave_controller_and_payslip_snapshot_match_leave_balance_service(): void
    {
        LeaveSetting::create(['annual_leave_days' => 12, 'approval_required' => true]);

        $admin = User::factory()->create(['access_level' => 'super_admin']);
        $employee = Employee::create([
            'first_name' => 'Synced',
            'last_name' => 'Balance',
            'email' => 'synced-balance@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 10],
        ]);
        $paidType = LeaveType::create(['name' => 'Paid Time Off', 'is_paid' => true, 'default_days' => 12]);

        LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $paidType->id,
            'from_date' => '2026-07-05',
            'to_date' => '2026-07-06',
            'duration_days' => 2,
            'duration_hours' => 16,
            'status' => 'approved',
        ]);

        LeaveDeduction::create([
            'employee_id' => $employee->id,
            'deduction_date' => '2026-08-08',
            'billing_month' => '2026-08',
            'year' => 2026,
            'source_type' => 'late_arrival',
            'days' => 1,
            'reason' => 'Late arrival deduction',
            'idempotency_key' => "late_pair:{$employee->id}:2026-08:1",
        ]);

        $summary = app(LeaveBalanceService::class)->balanceSummary($employee, 2026);
        $this->assertEquals(10.0, $summary['entitlement']);
        $this->assertEquals(2.0, $summary['approved_leave_days']);
        $this->assertEquals(1.0, $summary['deducted_leave_days']);
        $this->assertEquals(3.0, $summary['used']);
        $this->assertEquals(7.0, $summary['remaining']);

        // LeaveController create form reflects the deducted remaining balance (7.00)
        $this->actingAs($admin)
            ->get(route('leaves.requests.create', ['year' => 2026, 'employee_id' => $employee->id]))
            ->assertOk()
            ->assertSee('3.00')
            ->assertSee('7.00');

        // PayslipSnapshotService leave_rows matches LeaveBalanceService
        $payslip = PayrollPayslip::create([
            'employee_id' => $employee->id,
            'reference' => 'SYNC-SLIP',
            'name' => 'Synced balance slip',
            'date_from' => '2026-08-01',
            'date_to' => '2026-08-31',
            'status' => 'computed',
        ]);

        app(PayslipSnapshotService::class)->persist($payslip);
        $leaveRow = $payslip->fresh()->calculation_snapshot['leave_rows'][0];

        $this->assertEquals(10.00, $leaveRow['eligible']);
        $this->assertEquals(2.00, $leaveRow['previous_used']);
        $this->assertEquals(1.00, $leaveRow['availed']);
        $this->assertEquals(3.00, $leaveRow['total_availed']);
        $this->assertEquals(7.00, $leaveRow['closing_balance']);
    }
}
