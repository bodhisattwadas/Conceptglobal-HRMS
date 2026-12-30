<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\LeavePendingWork;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\WorkFromHomeDay;
use App\Services\LeaveBalanceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeaveEditAndDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function seedEnvironment(): array
    {
        LeaveSetting::firstOrCreate([], ['annual_leave_days' => 12, 'approval_required' => true]);

        $paidLeaveType = LeaveType::firstOrCreate(
            ['name' => 'Casual Leave'],
            ['approval' => 'By Employee Manager', 'color' => '#6f5b9a', 'is_paid' => true, 'default_days' => 12]
        );
        $unpaidLeaveType = LeaveType::firstOrCreate(
            ['name' => 'Unpaid Leave'],
            ['approval' => 'By Employee Manager', 'color' => '#64748b', 'is_paid' => false, 'default_days' => 0]
        );
        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'is_paid' => false]
        );

        $companyA = Company::create(['name' => 'Leave Co A', 'is_active' => true]);
        $companyB = Company::create(['name' => 'Leave Co B', 'is_active' => true]);

        $employeeUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Asha',
            'last_name' => 'Leave',
            'email' => 'asha-leave@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 5],
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $companyA->id,
            'is_active' => true,
        ]);

        $peerUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $peer = Employee::create([
            'user_id' => $peerUser->id,
            'first_name' => 'Peer',
            'last_name' => 'Leave',
            'email' => 'peer-leave@example.test',
            'is_active' => true,
            'additional_info' => ['annual_leave_days' => 5],
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'is_active' => true,
        ]);

        $admin = User::factory()->create(['access_level' => 'super_admin']);

        return compact('paidLeaveType', 'unpaidLeaveType', 'wfhType', 'companyA', 'companyB', 'employeeUser', 'employee', 'peerUser', 'peer', 'admin');
    }

    private function createLeave(
        Employee $employee,
        LeaveType $leaveType,
        string $fromDate,
        string $toDate,
        string $status,
        float $days = 1,
        string $description = 'Test leave'
    ): LeaveRequest {
        return LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'company_id' => $employee->workInformation?->company_id,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'duration_days' => $days,
            'duration_hours' => $days * 8,
            'remaining_legal_leaves' => 5,
            'description' => $description,
            'status' => $status,
        ]);
    }

    public function test_super_admin_can_edit_and_delete_leaves_across_all_statuses_including_inactive_employee_and_balance_recalculation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata'));
        $env = $this->seedEnvironment();
        $balanceService = app(LeaveBalanceService::class);

        $draft = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-03', '2026-08-03', 'draft', 1, 'Draft leave');
        $pending = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-04', '2026-08-04', 'to_approve', 1, 'Pending leave');
        $refused = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-05', '2026-08-05', 'refused', 1, 'Refused leave');
        $approved = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-10', '2026-08-10', 'approved', 1, 'Approved leave');

        LeavePendingWork::create([
            'leave_request_id' => $approved->id,
            'task' => 'Handover',
            'project' => 'HRMS',
            'description' => 'Notes',
        ]);

        $this->actingAs($env['admin']);

        // Edit draft, to_approve, refused
        foreach ([$draft, $pending, $refused] as $item) {
            $this->get(route('leaves.requests.edit', $item))->assertOk();
            $this->put(route('leaves.requests.update', $item), [
                'employee_id' => $env['employee']->id,
                'leave_type_id' => $env['paidLeaveType']->id,
                'company_id' => $env['companyA']->id,
                'from_date' => $item->from_date->toDateString(),
                'to_date' => $item->to_date->toDateString(),
                'description' => "Edited {$item->status}",
            ])->assertRedirect(route('leaves.requests.show', $item));

            $this->assertSame($item->status, $item->fresh()->status);
            $this->assertSame("Edited {$item->status}", $item->fresh()->description);
        }

        // Initial balance: 5 entitlement - 1 approved = 4 remaining
        $this->assertSame(4.0, $balanceService->remainingLeaveDays($env['employee'], 2026));

        // Edit approved paid leave from 1 day (Aug 10) to 3 days (Aug 10..Aug 12) -> remaining drops to 2.0
        $this->put(route('leaves.requests.update', $approved), [
            'employee_id' => $env['employee']->id,
            'leave_type_id' => $env['paidLeaveType']->id,
            'company_id' => $env['companyA']->id,
            'from_date' => '2026-08-10',
            'to_date' => '2026-08-12',
            'description' => 'Extended approved leave',
        ])->assertRedirect(route('leaves.requests.show', $approved));

        $approved->refresh();
        $this->assertSame('approved', $approved->status);
        $this->assertEquals(3.0, (float) $approved->duration_days);
        $this->assertEquals(2.0, (float) $approved->remaining_legal_leaves);
        $this->assertSame(2.0, $balanceService->remainingLeaveDays($env['employee'], 2026));
        $this->get(route('leaves.my', ['employee_id' => $env['employee']->id, 'year' => 2026]))
            ->assertOk()
            ->assertSee('2.00');

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'leave.updated',
            'auditable_type' => LeaveRequest::class,
            'auditable_id' => $approved->id,
        ]);

        // Archived / inactive employee leave can be edited by super_admin
        $inactiveEmployee = Employee::create([
            'first_name' => 'Archived',
            'last_name' => 'Worker',
            'email' => 'archived-leave@example.test',
            'is_active' => false,
            'additional_info' => ['annual_leave_days' => 10],
        ]);
        $inactiveLeave = $this->createLeave($inactiveEmployee, $env['paidLeaveType'], '2026-09-07', '2026-09-07', 'approved', 1, 'Inactive emp leave');

        $this->get(route('leaves.requests.edit', $inactiveLeave))
            ->assertOk()
            ->assertSee('Archived Worker (Inactive)');

        $this->put(route('leaves.requests.update', $inactiveLeave), [
            'employee_id' => $inactiveEmployee->id,
            'leave_type_id' => $env['paidLeaveType']->id,
            'from_date' => '2026-09-08',
            'to_date' => '2026-09-09',
            'description' => 'Updated inactive leave',
        ])->assertRedirect(route('leaves.requests.show', $inactiveLeave));

        $this->assertSame($inactiveEmployee->id, $inactiveLeave->fresh()->employee_id);
        $this->assertEquals(2.0, (float) $inactiveLeave->fresh()->duration_days);

        // Super admin deletes draft, to_approve, refused, and approved leaves -> approved balance restored to 5.0
        foreach ([$draft, $pending, $refused, $approved] as $deletable) {
            $id = $deletable->id;
            $this->delete(route('leaves.requests.destroy', $deletable))
                ->assertRedirect(route('leaves.requests'))
                ->assertSessionHas('status', 'Leave request deleted.');

            $this->assertDatabaseMissing('leave_requests', ['id' => $id]);
            $this->assertSame(1, AuditLog::where('event', 'leave.deleted')->where('auditable_id', $id)->count());
        }

        $this->assertDatabaseMissing('leave_pending_works', ['leave_request_id' => $approved->id]);
        $this->assertSame(5.0, $balanceService->remainingLeaveDays($env['employee'], 2026));
        $this->get(route('leaves.my', ['employee_id' => $env['employee']->id, 'year' => 2026]))
            ->assertOk()
            ->assertSee('5.00');
    }

    public function test_leave_update_and_submit_enforce_working_days_overlap_and_balance_checks_excluding_self(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata'));
        $env = $this->seedEnvironment();

        // Weekend-only draft fails submitRequest working-day validation
        $weekendDraft = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-08', '2026-08-09', 'draft', 0, 'Weekend draft');
        $this->actingAs($env['admin'])
            ->post(route('leaves.requests.submit', $weekendDraft))
            ->assertSessionHasErrors(['from_date', 'to_date']);
        $this->assertSame('draft', $weekendDraft->fresh()->status);

        // Valid weekday draft submits cleanly
        $validDraft = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-10', '2026-08-11', 'draft', 2, 'Weekday draft');
        $this->actingAs($env['employeeUser'])
            ->post(route('leaves.requests.submit', $validDraft))
            ->assertRedirect(route('leaves.requests.show', $validDraft))
            ->assertSessionHas('status', 'Leave request submitted.');
        $this->assertSame('to_approve', $validDraft->fresh()->status);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'leave.submitted',
            'auditable_id' => $validDraft->id,
        ]);

        // Re-submitting non-draft fails for admin (validation error) and employee (403)
        $this->actingAs($env['admin'])
            ->post(route('leaves.requests.submit', $validDraft))
            ->assertSessionHasErrors('leave');
        $this->actingAs($env['employeeUser'])
            ->post(route('leaves.requests.submit', $validDraft))
            ->assertForbidden();

        // Weekend rejection on update
        $this->actingAs($env['employeeUser'])
            ->put(route('leaves.requests.update', $validDraft), [
                'leave_type_id' => $env['paidLeaveType']->id,
                'from_date' => '2026-08-15', // Saturday
                'to_date' => '2026-08-16', // Sunday
                'description' => 'Weekend update',
            ])->assertSessionHasErrors(['from_date', 'to_date']);

        // Overlap with another approved leave & active WFH day rejected, while editing own dates (excluding self) succeeds
        $otherApproved = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-17', '2026-08-18', 'approved', 2, 'Other approved');
        $wfh = $this->createLeave($env['employee'], $env['wfhType'], '2026-08-20', '2026-08-20', 'approved', 1, 'WFH day');
        WorkFromHomeDay::create([
            'leave_request_id' => $wfh->id,
            'employee_id' => $env['employee']->id,
            'wfh_date' => '2026-08-20',
            'billing_month' => '2026-08',
            'tier' => 'intimation',
            'status' => 'intimated',
        ]);

        $this->actingAs($env['employeeUser'])
            ->put(route('leaves.requests.update', $validDraft), [
                'leave_type_id' => $env['paidLeaveType']->id,
                'from_date' => '2026-08-17',
                'to_date' => '2026-08-17',
                'description' => 'Overlaps other leave',
            ])->assertSessionHasErrors('from_date');

        $this->actingAs($env['employeeUser'])
            ->put(route('leaves.requests.update', $validDraft), [
                'leave_type_id' => $env['paidLeaveType']->id,
                'from_date' => '2026-08-20',
                'to_date' => '2026-08-20',
                'description' => 'Overlaps WFH',
            ])->assertSessionHasErrors('from_date');

        // Self-overlap check: updating Aug 10..11 -> Aug 10..12 succeeds (3 days remaining = 5 - 2 = 3)
        $this->actingAs($env['employeeUser'])
            ->put(route('leaves.requests.update', $validDraft), [
                'leave_type_id' => $env['paidLeaveType']->id,
                'from_date' => '2026-08-10',
                'to_date' => '2026-08-12',
                'description' => 'Self overlap allowed',
            ])->assertSessionHasNoErrors()->assertRedirect(route('leaves.requests.show', $validDraft));

        // Balance check: remaining is 3.0; requesting 4 paid days (Aug 10..13) fails, but 4 unpaid days succeeds
        $this->actingAs($env['employeeUser'])
            ->put(route('leaves.requests.update', $validDraft), [
                'leave_type_id' => $env['paidLeaveType']->id,
                'from_date' => '2026-08-10',
                'to_date' => '2026-08-13',
                'description' => 'Exceeds paid balance',
            ])->assertSessionHasErrors('from_date');

        $this->actingAs($env['employeeUser'])
            ->put(route('leaves.requests.update', $validDraft), [
                'leave_type_id' => $env['unpaidLeaveType']->id,
                'from_date' => '2026-08-10',
                'to_date' => '2026-08-13',
                'description' => 'Unpaid leave allowed',
            ])->assertSessionHasNoErrors()->assertRedirect(route('leaves.requests.show', $validDraft));

        $this->assertSame($otherApproved->id, $otherApproved->fresh()->id);
    }

    public function test_employee_edit_delete_permissions_idor_and_anti_spoofing(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata'));
        $env = $this->seedEnvironment();

        $ownDraft = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-03', '2026-08-03', 'draft', 1, 'Own draft');
        $ownPending = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-04', '2026-08-04', 'to_approve', 1, 'Own pending');
        $ownRefused = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-05', '2026-08-05', 'refused', 1, 'Own refused');
        $ownApproved = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-06', '2026-08-06', 'approved', 1, 'Own approved');
        $peerDraft = $this->createLeave($env['peer'], $env['paidLeaveType'], '2026-08-07', '2026-08-07', 'draft', 1, 'Peer draft');

        $this->actingAs($env['employeeUser']);

        // Edit/update own draft & to_approve with anti-spoofing
        foreach ([$ownDraft, $ownPending] as $editable) {
            $this->get(route('leaves.requests.edit', $editable))->assertOk();
            $this->put(route('leaves.requests.update', $editable), [
                'employee_id' => $env['peer']->id,
                'company_id' => $env['companyB']->id,
                'status' => 'approved',
                'leave_type_id' => $env['paidLeaveType']->id,
                'from_date' => $editable->from_date->toDateString(),
                'to_date' => $editable->to_date->toDateString(),
                'description' => 'Updated safely',
            ])->assertRedirect(route('leaves.requests.show', $editable));

            $editable->refresh();
            $this->assertSame($env['employee']->id, $editable->employee_id);
            $this->assertSame($env['companyA']->id, $editable->company_id);
            $this->assertSame('Updated safely', $editable->description);
        }
        $this->assertSame('draft', $ownDraft->fresh()->status);
        $this->assertSame('to_approve', $ownPending->fresh()->status);

        // Employee cannot edit refused or approved
        foreach ([$ownRefused, $ownApproved] as $nonEditable) {
            $this->get(route('leaves.requests.edit', $nonEditable))->assertForbidden();
            $this->put(route('leaves.requests.update', $nonEditable), [
                'leave_type_id' => $env['paidLeaveType']->id,
                'from_date' => $nonEditable->from_date->toDateString(),
                'to_date' => $nonEditable->to_date->toDateString(),
                'description' => 'Blocked edit',
            ])->assertForbidden();
        }

        // Employee cannot delete approved
        $this->delete(route('leaves.requests.destroy', $ownApproved))->assertForbidden();
        $this->assertDatabaseHas('leave_requests', ['id' => $ownApproved->id]);

        // Employee can delete own draft, to_approve, and refused
        foreach ([$ownDraft, $ownPending, $ownRefused] as $deletable) {
            $id = $deletable->id;
            $this->delete(route('leaves.requests.destroy', $deletable))
                ->assertRedirect(route('leaves.requests'))
                ->assertSessionHas('status', 'Leave request deleted.');
            $this->assertDatabaseMissing('leave_requests', ['id' => $id]);
        }

        // Peer IDOR checks
        $this->get(route('leaves.requests.edit', $peerDraft))->assertForbidden();
        $this->put(route('leaves.requests.update', $peerDraft), [
            'leave_type_id' => $env['paidLeaveType']->id,
            'from_date' => '2026-08-07',
            'to_date' => '2026-08-07',
        ])->assertForbidden();
        $this->post(route('leaves.requests.submit', $peerDraft))->assertForbidden();
        $this->delete(route('leaves.requests.destroy', $peerDraft))->assertForbidden();
        $this->assertDatabaseHas('leave_requests', ['id' => $peerDraft->id]);
    }

    public function test_wfh_segregation_returns_404_and_blade_views_render_leave_edit_and_delete_controls(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata'));
        $env = $this->seedEnvironment();

        $wfhRequest = $this->createLeave($env['employee'], $env['wfhType'], '2026-08-03', '2026-08-03', 'draft', 1, 'WFH entry');
        $normalDraft = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-04', '2026-08-04', 'draft', 1, 'Normal draft');
        $normalPending = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-05', '2026-08-05', 'to_approve', 1, 'Normal pending');
        $normalRefused = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-06', '2026-08-06', 'refused', 1, 'Normal refused');
        $normalApproved = $this->createLeave($env['employee'], $env['paidLeaveType'], '2026-08-07', '2026-08-07', 'approved', 1, 'Normal approved');

        // Segregation: WFH records 404 on Leave routes
        foreach ([$env['admin'], $env['employeeUser']] as $actor) {
            $this->actingAs($actor);
            $this->get(route('leaves.requests.edit', $wfhRequest))->assertNotFound();
            $this->put(route('leaves.requests.update', $wfhRequest), [
                'leave_type_id' => $env['paidLeaveType']->id,
                'from_date' => '2026-08-03',
                'to_date' => '2026-08-03',
            ])->assertNotFound();
            $this->post(route('leaves.requests.submit', $wfhRequest))->assertNotFound();
            $this->delete(route('leaves.requests.destroy', $wfhRequest))->assertNotFound();
        }

        // Cannot switch a normal leave to WFH leave_type_id on update
        $this->actingAs($env['employeeUser'])
            ->put(route('leaves.requests.update', $normalDraft), [
                'leave_type_id' => $env['wfhType']->id,
                'from_date' => '2026-08-04',
                'to_date' => '2026-08-04',
            ])->assertSessionHasErrors('leave_type_id');

        // LeaveBalanceService::leaveHistory exposes id and employee_id
        $history = app(LeaveBalanceService::class)->leaveHistory($env['employee'], 2026);
        $entry = $history->firstWhere('id', $normalDraft->id);
        $this->assertNotNull($entry);
        $this->assertSame($env['employee']->id, $entry['employee_id']);

        // Employee UI assertions on leaves.requests, leaves.request-show, leaves.edit-request, leaves.my
        $empRequests = $this->actingAs($env['employeeUser'])->get(route('leaves.requests', ['year' => 2026]))->assertOk();
        $empRequests
            ->assertSee(route('leaves.requests.edit', $normalDraft), false)
            ->assertSee(route('leaves.requests.edit', $normalPending), false)
            ->assertDontSee(route('leaves.requests.edit', $normalRefused), false)
            ->assertDontSee(route('leaves.requests.edit', $normalApproved), false)
            ->assertSee('action="'.route('leaves.requests.destroy', $normalRefused).'"', false)
            ->assertDontSee('action="'.route('leaves.requests.destroy', $normalApproved).'"', false);

        $this->actingAs($env['employeeUser'])->get(route('leaves.requests.show', $normalDraft))
            ->assertOk()
            ->assertSee(route('leaves.requests.edit', $normalDraft), false)
            ->assertSee('action="'.route('leaves.requests.submit', $normalDraft).'"', false)
            ->assertSee('Delete Draft');

        $this->actingAs($env['employeeUser'])->get(route('leaves.requests.show', $normalApproved))
            ->assertOk()
            ->assertDontSee(route('leaves.requests.edit', $normalApproved), false)
            ->assertDontSee('action="'.route('leaves.requests.destroy', $normalApproved).'"', false);

        $this->actingAs($env['employeeUser'])->get(route('leaves.requests.edit', $normalDraft))
            ->assertOk()
            ->assertSee('action="'.route('leaves.requests.update', $normalDraft).'"', false)
            ->assertSee('flatpickr')
            ->assertSee('disableWeekends');

        $this->actingAs($env['employeeUser'])->get(route('leaves.my', ['year' => 2026]))
            ->assertOk()
            ->assertSee(route('leaves.requests.edit', $normalDraft), false)
            ->assertSee('action="'.route('leaves.requests.destroy', $normalRefused).'"', false)
            ->assertDontSee('action="'.route('leaves.requests.destroy', $normalApproved).'"', false);

        // Super admin UI assertions on leaves.requests, leaves.request-show, leaves.my
        $this->actingAs($env['admin'])->get(route('leaves.requests', ['year' => 2026]))
            ->assertOk()
            ->assertSee(route('leaves.requests.edit', $normalApproved), false)
            ->assertSee('action="'.route('leaves.requests.destroy', $normalApproved).'"', false);

        $this->actingAs($env['admin'])->get(route('leaves.requests.show', $normalApproved))
            ->assertOk()
            ->assertSee(route('leaves.requests.edit', $normalApproved), false)
            ->assertSee('action="'.route('leaves.requests.destroy', $normalApproved).'"', false);

        $this->actingAs($env['admin'])->get(route('leaves.my', ['employee_id' => $env['employee']->id, 'year' => 2026]))
            ->assertOk()
            ->assertSee(route('leaves.requests.edit', $normalApproved), false)
            ->assertSee('action="'.route('leaves.requests.destroy', $normalApproved).'"', false);
    }
}
