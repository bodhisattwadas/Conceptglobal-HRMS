<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LeaveType;
use App\Models\User;
use App\Models\WorkFromHomeDay;
use App\Models\WorkFromHomeStatusLog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WfhEditAndDeleteTest extends TestCase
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
        $wfhType = LeaveType::firstOrCreate(
            ['code' => LeaveType::WORK_FROM_HOME_CODE],
            ['name' => 'Work From Home', 'is_paid' => false]
        );
        $paidLeaveType = LeaveType::firstOrCreate(
            ['name' => 'Paid Leave'],
            ['approval' => 'By Employee Manager', 'color' => '#6f5b9a', 'is_paid' => true, 'default_days' => 12]
        );

        $companyA = Company::create(['name' => 'Company Alpha', 'is_active' => true]);
        $companyB = Company::create(['name' => 'Company Beta', 'is_active' => true]);

        $srManagerUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $srManager = Employee::create([
            'user_id' => $srManagerUser->id,
            'first_name' => 'Sr',
            'last_name' => 'Manager',
            'email' => 'wfh-sr-mgr@example.test',
            'is_active' => true,
        ]);

        $employeeUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $employee = Employee::create([
            'user_id' => $employeeUser->id,
            'first_name' => 'Remote',
            'last_name' => 'Worker',
            'email' => 'wfh-worker@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $employee->id,
            'company_id' => $companyA->id,
            'reporting_manager_id' => $srManager->id,
            'is_active' => true,
        ]);

        $peerUser = User::factory()->create(['access_level' => 'employee', 'module_permissions' => []]);
        $peer = Employee::create([
            'user_id' => $peerUser->id,
            'first_name' => 'Peer',
            'last_name' => 'Worker',
            'email' => 'wfh-peer@example.test',
            'is_active' => true,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $peer->id,
            'company_id' => $companyB->id,
            'reporting_manager_id' => $srManager->id,
            'is_active' => true,
        ]);

        $admin = User::factory()->create(['access_level' => 'super_admin']);

        return compact('wfhType', 'paidLeaveType', 'companyA', 'companyB', 'srManager', 'employeeUser', 'employee', 'peerUser', 'peer', 'admin');
    }

    private function createWfhRequest(
        array $env,
        Employee $employee,
        array $dates,
        string $status,
        string $tier = 'intimation',
        ?Carbon $requestedAt = null
    ): LeaveRequest {
        sort($dates);
        $request = LeaveRequest::create([
            'employee_id' => $employee->id,
            'leave_type_id' => $env['wfhType']->id,
            'company_id' => $employee->workInformation?->company_id,
            'from_date' => $dates[0],
            'to_date' => $dates[count($dates) - 1],
            'requested_dates' => $dates,
            'duration_days' => count($dates),
            'duration_hours' => count($dates) * 8,
            'remaining_legal_leaves' => 0,
            'description' => "WFH {$status}",
            'status' => $status,
            'wfh_tier' => $tier,
            'intimated_to_employee_id' => ($status === 'approved' && $tier === 'intimation') ? $env['srManager']->id : null,
            'intimated_at' => ($status === 'approved' && $tier === 'intimation') ? ($requestedAt ?? now()) : null,
            'requested_at' => $requestedAt ?? ($status === 'draft' ? null : now()),
            'approved_at' => $status === 'approved' ? now() : null,
            'approved_by' => $status === 'approved' ? 'Admin' : null,
        ]);

        $dayStatus = match ($status) {
            'approved' => $tier === 'sr_manager_approval' ? 'approved' : 'intimated',
            default => $status,
        };

        foreach ($dates as $idx => $date) {
            $dayTier = $idx < 2 && $tier === 'intimation' ? 'intimation' : $tier;
            WorkFromHomeDay::create([
                'leave_request_id' => $request->id,
                'employee_id' => $employee->id,
                'wfh_date' => $date,
                'billing_month' => substr($date, 0, 7),
                'tier' => $dayTier,
                'status' => $dayStatus === 'approved' && $dayTier === 'intimation' ? 'intimated' : $dayStatus,
                'sr_manager_id' => $env['srManager']->id,
                'applied_at' => in_array($status, ['to_approve', 'approved'], true) ? ($requestedAt ?? now()) : null,
                'approved_at' => ($status === 'approved' && $dayTier === 'sr_manager_approval') ? now() : null,
                'approved_by' => ($status === 'approved' && $dayTier === 'sr_manager_approval') ? $env['admin']->id : null,
            ]);
        }

        WorkFromHomeStatusLog::create([
            'leave_request_id' => $request->id,
            'user_id' => $env['admin']->id,
            'from_status' => null,
            'to_status' => $status,
            'reason' => 'Seeded for test',
        ]);

        return $request;
    }

    public function test_super_admin_can_edit_wfh_across_draft_to_approve_refused_and_approved_including_inactive_employee_and_mixed_day_tiers(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata')); // Monday
        $env = $this->seedEnvironment();

        // 1. Draft, to_approve, refused edits by super_admin
        $draft = $this->createWfhRequest($env, $env['employee'], ['2026-08-03'], 'draft');
        $pending = $this->createWfhRequest($env, $env['employee'], ['2026-08-04'], 'to_approve', 'sr_manager_approval');
        $refused = $this->createWfhRequest($env, $env['employee'], ['2026-08-05'], 'refused');

        $this->actingAs($env['admin']);

        $this->get(route('work-from-home.requests.edit', $draft))->assertOk();
        $this->put(route('work-from-home.requests.update', $draft), [
            'employee_id' => $env['employee']->id,
            'company_id' => $env['companyA']->id,
            'specific_dates' => ['2026-08-06', '2026-08-07'],
            'description' => 'Updated draft WFH',
        ])->assertRedirect(route('work-from-home.requests.show', $draft));
        $this->assertSame('draft', $draft->fresh()->status);
        $this->assertSame(['2026-08-06', '2026-08-07'], $draft->fresh()->requested_dates);
        $this->assertSame(['draft', 'draft'], $draft->wfhDays()->orderBy('wfh_date')->pluck('status')->all());

        $this->put(route('work-from-home.requests.update', $pending), [
            'employee_id' => $env['employee']->id,
            'company_id' => $env['companyA']->id,
            'specific_dates' => ['2026-08-10', '2026-08-11'],
            'description' => 'Updated pending WFH',
        ])->assertRedirect(route('work-from-home.requests.show', $pending));
        $this->assertSame('to_approve', $pending->fresh()->status);
        $this->assertSame(['to_approve', 'to_approve'], $pending->wfhDays()->orderBy('wfh_date')->pluck('status')->all());

        $this->put(route('work-from-home.requests.update', $refused), [
            'employee_id' => $env['employee']->id,
            'company_id' => $env['companyA']->id,
            'specific_dates' => ['2026-08-12'],
            'description' => 'Updated refused WFH',
        ])->assertRedirect(route('work-from-home.requests.show', $refused));
        $this->assertSame('refused', $refused->fresh()->status);
        $this->assertSame(['refused'], $refused->wfhDays()->pluck('status')->all());

        // Clear draft/pending/refused days before testing approved mixed-tier sync cleanly
        foreach ([$draft, $pending, $refused] as $item) {
            $item->wfhDays()->delete();
            $item->delete();
        }

        // 2. Approved request edited from 2 intimation days to 3 mixed days (days 1-2 intimated, day 3 approved), then back to 2 intimation days
        $approved = $this->createWfhRequest($env, $env['employee'], ['2026-08-03', '2026-08-04'], 'approved', 'intimation');

        $this->put(route('work-from-home.requests.update', $approved), [
            'employee_id' => $env['employee']->id,
            'company_id' => $env['companyA']->id,
            'specific_dates' => ['2026-08-03', '2026-08-04', '2026-08-13'],
            'description' => 'Expanded approved to 3 days',
        ])->assertRedirect(route('work-from-home.requests.show', $approved));

        $approved->refresh();
        $this->assertSame('approved', $approved->status);
        $this->assertSame('sr_manager_approval', $approved->wfh_tier);
        $this->assertNull($approved->intimated_to_employee_id);
        $this->assertNull($approved->intimated_at);
        $this->assertNotNull($approved->approved_at);

        $mixedDays = $approved->wfhDays()->orderBy('wfh_date')->get();
        $this->assertCount(3, $mixedDays);
        $this->assertSame(['intimation', 'intimation', 'sr_manager_approval'], $mixedDays->pluck('tier')->all());
        $this->assertSame(['intimated', 'intimated', 'approved'], $mixedDays->pluck('status')->all());
        $this->assertNull($mixedDays[0]->approved_at);
        $this->assertNull($mixedDays[1]->approved_at);
        $this->assertNotNull($mixedDays[2]->approved_at);
        $this->assertSame($env['admin']->id, $mixedDays[2]->approved_by);

        // Shrink back to 2 intimation days -> restores intimation metadata
        $this->put(route('work-from-home.requests.update', $approved), [
            'employee_id' => $env['employee']->id,
            'company_id' => $env['companyA']->id,
            'specific_dates' => ['2026-08-03', '2026-08-04'],
            'description' => 'Shrunk back to 2 days',
        ])->assertRedirect(route('work-from-home.requests.show', $approved));

        $approved->refresh();
        $this->assertSame('intimation', $approved->wfh_tier);
        $this->assertSame($env['srManager']->id, $approved->intimated_to_employee_id);
        $this->assertNotNull($approved->intimated_at);
        $this->assertSame(['intimated', 'intimated'], $approved->wfhDays()->orderBy('wfh_date')->pluck('status')->all());

        // 3. Super admin can edit a WFH request for an inactive/archived employee
        $inactiveEmployee = Employee::create([
            'first_name' => 'Archived',
            'last_name' => 'Tester',
            'email' => 'archived-wfh@example.test',
            'is_active' => false,
        ]);
        EmployeeWorkInformation::create([
            'employee_id' => $inactiveEmployee->id,
            'company_id' => $env['companyA']->id,
            'is_active' => false,
        ]);
        $inactiveWfh = $this->createWfhRequest($env, $inactiveEmployee, ['2026-09-07'], 'approved', 'intimation');

        $this->get(route('work-from-home.requests.edit', $inactiveWfh))
            ->assertOk()
            ->assertSee('Archived Tester (Inactive)');

        $this->put(route('work-from-home.requests.update', $inactiveWfh), [
            'employee_id' => $inactiveEmployee->id,
            'company_id' => $env['companyA']->id,
            'specific_dates' => ['2026-09-08'],
            'description' => 'Edited inactive employee WFH',
        ])->assertRedirect(route('work-from-home.requests.show', $inactiveWfh));

        $this->assertSame(['2026-09-08'], $inactiveWfh->fresh()->requested_dates);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'wfh.updated',
            'auditable_type' => LeaveRequest::class,
            'auditable_id' => $inactiveWfh->id,
        ]);

        // 4. Cancelled WFH returns 409 on edit/update for super_admin
        $cancelled = $this->createWfhRequest($env, $env['peer'], ['2026-09-10'], 'cancelled');
        $this->get(route('work-from-home.requests.edit', $cancelled))->assertStatus(409);
        $this->put(route('work-from-home.requests.update', $cancelled), [
            'employee_id' => $env['peer']->id,
            'company_id' => $env['companyB']->id,
            'specific_dates' => ['2026-09-11'],
            'description' => 'Cannot edit cancelled',
        ])->assertStatus(409);
    }

    public function test_super_admin_can_delete_wfh_in_all_statuses_cleaning_days_logs_and_freeing_monthly_quota(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata'));
        $env = $this->seedEnvironment();

        // Fill all 4 August quota slots with an approved 2-day request and a to_approve 2-day request
        $approvedTwoDays = $this->createWfhRequest($env, $env['employee'], ['2026-08-03', '2026-08-04'], 'approved', 'intimation');
        $pendingTwoDays = $this->createWfhRequest($env, $env['employee'], ['2026-08-10', '2026-08-11'], 'to_approve', 'sr_manager_approval');

        // Confirm quota is full (5th day blocked)
        $this->actingAs($env['employeeUser'])
            ->post(route('work-from-home.requests.store'), [
                'specific_dates' => ['2026-08-17'],
                'description' => 'Over quota',
            ])->assertSessionHasErrors('from_date');

        // Super admin deletes approved and to_approve requests -> quota freed & days/logs cleaned
        foreach ([$approvedTwoDays, $pendingTwoDays] as $wfh) {
            $id = $wfh->id;
            $this->actingAs($env['admin'])
                ->delete(route('work-from-home.requests.destroy', $wfh))
                ->assertRedirect(route('work-from-home.requests'))
                ->assertSessionHas('status', 'Work from home request deleted.');

            $this->assertDatabaseMissing('leave_requests', ['id' => $id]);
            $this->assertDatabaseMissing('work_from_home_days', ['leave_request_id' => $id]);
            $this->assertDatabaseMissing('work_from_home_status_logs', ['leave_request_id' => $id]);
            $this->assertSame(1, AuditLog::where('event', 'wfh.deleted')->where('auditable_id', $id)->count());
        }

        // Employee can now submit new August WFH requests using freed quota
        $this->actingAs($env['employeeUser'])
            ->post(route('work-from-home.requests.store'), [
                'specific_dates' => ['2026-08-17', '2026-08-18'],
                'description' => 'Reclaimed quota WFH',
            ])->assertSessionHasNoErrors()->assertRedirect();

        // Super admin can also delete draft, refused, and cancelled WFH requests
        foreach (['draft', 'refused', 'cancelled'] as $status) {
            $item = $this->createWfhRequest($env, $env['peer'], ['2026-09-14'], $status);
            $id = $item->id;

            $this->actingAs($env['admin'])
                ->delete(route('work-from-home.requests.destroy', $item))
                ->assertRedirect(route('work-from-home.requests'));

            $this->assertDatabaseMissing('leave_requests', ['id' => $id]);
            $this->assertDatabaseMissing('work_from_home_days', ['leave_request_id' => $id]);
            $this->assertDatabaseMissing('work_from_home_status_logs', ['leave_request_id' => $id]);
        }
    }

    public function test_employee_edit_and_delete_permissions_lead_time_nuances_anti_spoofing_and_redirects(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 10, 9, 0, 0, 'Asia/Kolkata')); // Monday
        $env = $this->seedEnvironment();

        // Use 2 intimation days first so subsequent slots are days 3-4 (sr_manager_approval)
        $this->createWfhRequest($env, $env['employee'], ['2026-08-03', '2026-08-04'], 'approved', 'intimation');

        // Pending request submitted on Monday Aug 10 for Thursday Aug 13 & Friday Aug 14 (was >=2 working days when applied)
        $pending = $this->createWfhRequest(
            $env,
            $env['employee'],
            ['2026-08-13', '2026-08-14'],
            'to_approve',
            'sr_manager_approval',
            Carbon::create(2026, 8, 10, 9, 0, 0, 'Asia/Kolkata')
        );

        // Advance time to Thursday Aug 13 (0 working days before Aug 13, and only 1 working day before Aug 14)
        Carbon::setTestNow(Carbon::create(2026, 8, 13, 9, 0, 0, 'Asia/Kolkata'));
        $this->actingAs($env['employeeUser']);

        // Updating description & removing Aug 14 (keeping existing Aug 13) succeeds without false lead-time lockout
        $this->put(route('work-from-home.requests.update', $pending), [
            'employee_id' => $env['peer']->id,
            'company_id' => $env['companyB']->id,
            'status' => 'approved',
            'specific_dates' => ['2026-08-13'],
            'description' => 'Updated plan keeping existing date',
        ])->assertRedirect(route('work-from-home.requests.show', $pending));

        $pending->refresh();
        $this->assertSame($env['employee']->id, $pending->employee_id);
        $this->assertSame($env['companyA']->id, $pending->company_id);
        $this->assertSame('to_approve', $pending->status);
        $this->assertSame(['2026-08-13'], $pending->requested_dates);

        // Adding a NEW date inside 2 working days (Fri Aug 14 on Thu Aug 13 = only 1 working day) is rejected
        $this->put(route('work-from-home.requests.update', $pending), [
            'specific_dates' => ['2026-08-13', '2026-08-14'],
            'description' => 'Trying to add too-soon new date',
        ])->assertSessionHasErrors('from_date');

        // Adding a NEW date >= 2 working days ahead (Mon Aug 17 on Thu Aug 13 = Fri, Mon = 2 working days) succeeds
        $this->put(route('work-from-home.requests.update', $pending), [
            'specific_dates' => ['2026-08-13', '2026-08-17'],
            'description' => 'Added date with sufficient lead time',
        ])->assertSessionHasNoErrors()->assertRedirect(route('work-from-home.requests.show', $pending));
        $this->assertSame(['2026-08-13', '2026-08-17'], $pending->fresh()->requested_dates);

        // Employee can edit draft & refused, and delete draft, to_approve, refused (redirecting to my-requests)
        $draft = $this->createWfhRequest($env, $env['employee'], ['2026-09-07'], 'draft');
        $refused = $this->createWfhRequest($env, $env['employee'], ['2026-09-08'], 'refused');

        $this->put(route('work-from-home.requests.update', $refused), [
            'employee_id' => $env['peer']->id,
            'company_id' => $env['companyB']->id,
            'status' => 'approved',
            'specific_dates' => ['2026-09-09'],
            'description' => 'Edited refused WFH',
        ])->assertRedirect(route('work-from-home.requests.show', $refused));
        $this->assertSame('refused', $refused->fresh()->status);

        foreach ([$draft, $pending, $refused] as $deletable) {
            $id = $deletable->id;
            $this->delete(route('work-from-home.requests.destroy', $deletable))
                ->assertRedirect(route('work-from-home.my-requests'))
                ->assertSessionHas('status', 'Work from home request deleted.');
            $this->assertDatabaseMissing('leave_requests', ['id' => $id]);
            $this->assertDatabaseMissing('work_from_home_days', ['leave_request_id' => $id]);
        }

        // Employee gets 403 on own approved or cancelled WFH, and on peer WFH
        $ownApproved = LeaveRequest::workFromHome()->where('employee_id', $env['employee']->id)->where('status', 'approved')->firstOrFail();
        $ownCancelled = $this->createWfhRequest($env, $env['employee'], ['2026-09-10'], 'cancelled');
        $peerDraft = $this->createWfhRequest($env, $env['peer'], ['2026-09-11'], 'draft');

        foreach ([$ownApproved, $ownCancelled, $peerDraft] as $forbidden) {
            $this->get(route('work-from-home.requests.edit', $forbidden))->assertForbidden();
            $this->put(route('work-from-home.requests.update', $forbidden), [
                'specific_dates' => ['2026-09-14'],
                'description' => 'Blocked',
            ])->assertForbidden();
            $this->delete(route('work-from-home.requests.destroy', $forbidden))->assertForbidden();
            $this->assertDatabaseHas('leave_requests', ['id' => $forbidden->id]);
        }
    }

    public function test_non_wfh_leave_request_returns_404_and_blade_views_render_expected_controls(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 8, 3, 9, 0, 0, 'Asia/Kolkata'));
        $env = $this->seedEnvironment();

        $normalLeave = LeaveRequest::create([
            'employee_id' => $env['employee']->id,
            'leave_type_id' => $env['paidLeaveType']->id,
            'company_id' => $env['companyA']->id,
            'from_date' => '2026-09-07',
            'to_date' => '2026-09-07',
            'duration_days' => 1,
            'duration_hours' => 8,
            'status' => 'draft',
            'description' => 'Regular leave',
        ]);

        foreach ([$env['admin'], $env['employeeUser']] as $actor) {
            $this->actingAs($actor);
            $this->get(route('work-from-home.requests.edit', $normalLeave))->assertNotFound();
            $this->put(route('work-from-home.requests.update', $normalLeave), [
                'specific_dates' => ['2026-09-08'],
                'description' => 'Wrong module',
            ])->assertNotFound();
            $this->delete(route('work-from-home.requests.destroy', $normalLeave))->assertNotFound();
        }

        // UI controls verification
        $draft = $this->createWfhRequest($env, $env['employee'], ['2026-08-03'], 'draft');
        $pending = $this->createWfhRequest($env, $env['employee'], ['2026-08-04'], 'to_approve', 'sr_manager_approval');
        $approved = $this->createWfhRequest($env, $env['employee'], ['2026-08-05'], 'approved', 'intimation');
        $cancelled = $this->createWfhRequest($env, $env['employee'], ['2026-08-06'], 'cancelled');

        $empList = $this->actingAs($env['employeeUser'])->get(route('work-from-home.my-requests'))->assertOk();
        $empList
            ->assertSee(route('work-from-home.requests.edit', $draft), false)
            ->assertSee(route('work-from-home.requests.edit', $pending), false)
            ->assertSee('action="'.route('work-from-home.requests.destroy', $pending).'"', false)
            ->assertDontSee(route('work-from-home.requests.edit', $approved), false)
            ->assertDontSee('action="'.route('work-from-home.requests.destroy', $approved).'"', false)
            ->assertDontSee('action="'.route('work-from-home.requests.destroy', $cancelled).'"', false);

        $this->actingAs($env['employeeUser'])->get(route('work-from-home.requests.show', $draft))
            ->assertOk()
            ->assertSee(route('work-from-home.requests.edit', $draft), false)
            ->assertSee('Delete Draft');

        $this->actingAs($env['employeeUser'])->get(route('work-from-home.requests.show', $approved))
            ->assertOk()
            ->assertDontSee(route('work-from-home.requests.edit', $approved), false)
            ->assertDontSee('action="'.route('work-from-home.requests.destroy', $approved).'"', false);

        $adminList = $this->actingAs($env['admin'])->get(route('work-from-home.requests'))->assertOk();
        $adminList
            ->assertSee(route('work-from-home.requests.edit', $approved), false)
            ->assertSee('action="'.route('work-from-home.requests.destroy', $approved).'"', false)
            ->assertSee('action="'.route('work-from-home.requests.destroy', $cancelled).'"', false)
            ->assertDontSee(route('work-from-home.requests.edit', $cancelled), false);

        $this->actingAs($env['admin'])->get(route('work-from-home.requests.show', $approved))
            ->assertOk()
            ->assertSee(route('work-from-home.requests.edit', $approved), false)
            ->assertSee('action="'.route('work-from-home.requests.destroy', $approved).'"', false);

        $this->actingAs($env['employeeUser'])->get(route('work-from-home.requests.edit', $pending))
            ->assertOk()
            ->assertSee('Sr.Manager approval must be requested at least 2 working days before the WFH date.')
            ->assertSee('flatpickr')
            ->assertSee('disableWeekends');
    }
}
