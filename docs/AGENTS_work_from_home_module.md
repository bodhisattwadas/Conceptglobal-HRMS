# AGENTS.md — Work From Home Management Module

## 1. Module Goal

Build and maintain a complete Work From Home (WFH) request and approval workflow for employees, reporting managers, HR, and administrators. WFH must remain separate from paid leave accounting while integrating with employees, attendance, companies, calendars, notifications, reporting, and audit history.

Before changing this module, also read the root `AGENTS.md` and `docs/AGENTS_attendance_and_leaves_module.md`.

## 2. Current Repository Implementation

The current module is implemented through:

- `app/Http/Controllers/WorkFromHomeController.php`
- `resources/views/work-from-home/`
- the `work-from-home.*` routes in `routes/web.php`
- `App\Models\LeaveRequest` records whose leave type is named `Work From Home`
- `StandardLeaveTypeSeeder`
- WFH cases in `tests/Feature/AttendanceLeaveTest.php`

Currently available features are request creation, request listing, status filtering, approval, refusal, reset to draft, annual summary reporting, and audit timestamps/IP values. WFH duration is inclusive calendar days at eight hours per day and does not reduce paid leave balance.

Do not assume these features make the module production-complete. The gaps below are part of the module scope.

## 3. Gap Audit and Priority

### P0 — Security and Workflow Integrity

- **WFH has two inconsistent entry paths.** The generic leave form exposes the WFH leave type and generic leave lists/reports do not exclude it. Route all WFH records through one service and keep them out of ordinary leave entitlement calculations and screens.
- **Employee access is missing.** All WFH routes are inside the `access:super_admin` group. Add employee self-service and manager/HR access without exposing company-wide data.
- **Authorization policies are missing.** Employees may view and change only their own requests; managers may act only on direct reports; HR/admin may act across their authorized company.
- **Action state guards are missing.** Approve/refuse only `to_approve` requests. Allow draft reset only for valid states and authorized actors. Prevent repeated or contradictory transitions.
- **Employee identity is client-controlled.** Employee submissions must derive `employee_id` from `auth()->user()->employee`, not a form field. Only authorized HR/admin users may select another employee.
- **Input scope validation is incomplete.** Validate status/year filters, company membership, description length, allowed dates, and active employees.
- **Overlap prevention is missing.** Reject overlapping WFH, approved leave, conflicting attendance, holidays, or incompatible schedules according to policy.
- **Audit records are incomplete.** Store stable approver/refuser user IDs and append immutable transition history. Names and IP strings alone are insufficient.

### P1 — Core Product Features

- A real **My Requests** page is missing; `_nav.blade.php` currently looks up a hard-coded `Mitchell Admin` record.
- Edit, submit, cancel/withdraw, and delete-draft actions are missing.
- Refusal and cancellation reasons are missing.
- Manager approval queues are not filtered to direct reports.
- Multi-level approval and delegate approver support are missing.
- WFH policy/configuration is missing: eligibility, advance notice, backdating, maximum consecutive/monthly days, weekdays/holidays, half days, working hours, required approval, and company-specific rules.
- Notifications are missing for submission, approval, refusal, cancellation, reminders, and escalations.
- Calendar/team overview and staffing-conflict visibility are missing.
- Attachments, comments, work-plan tasks, handover details, and activity history are missing from the UI.
- Attendance integration is missing. Approved WFH should create or annotate the expected attendance/work-location record without automatically marking unworked hours as attended.

### P2 — Reporting and Operations

- Reporting needs employee, department, manager, company, status, and date-range filters.
- Add CSV/XLSX/PDF export and aggregate days by employee/department/month.
- Add pagination to reporting; it currently loads all approved records for a year before taking 15.
- Add bulk approve/refuse actions with per-record authorization and validation.
- Add dashboards for pending age, approval turnaround time, utilization, and policy-limit exceptions.
- Add scheduled reminders, stale-request escalation, retention rules, and audit export.

## 4. Roles and Permissions

Use explicit permissions rather than broad route access:

| Permission | Capability |
|---|---|
| `wfh.request` | Create, edit, submit, withdraw, and view own requests |
| `wfh.team.view` | View direct-report requests and team calendar |
| `wfh.approve` | Approve/refuse authorized direct-report requests |
| `wfh.manage` | Manage company requests, policies, and overrides |
| `wfh.report` | View and export authorized reports |

Super administrators retain all capabilities. Enforce access through policies or dedicated middleware on every endpoint; hiding a button is not authorization.

## 5. Target Workflow

Use explicit, validated transitions:

```text
draft -> submitted -> approved
draft -> submitted -> refused
submitted -> withdrawn
refused -> draft
approved -> cancelled (authorized exception)
```

Record the actor, timestamp, optional reason, and source IP for each transition. Notifications must run only after a successful transaction. Concurrent decisions must not allow the same submitted request to be approved and refused.

## 6. Data Model Guidance

The current name-based discriminator (`leave_types.name = 'Work From Home'`) is fragile. Prefer a stable type code such as `WORK_FROM_HOME`, or introduce dedicated `work_from_home_requests`, `work_from_home_policies`, and `work_from_home_status_logs` tables when WFH-specific fields expand.

Minimum request data should include employee/company, start and end date/time, full/half-day mode, duration, reason, work plan, contact/location details, status, submitted actor/time, decision actor/time/reason, cancellation metadata, and timestamps. Index employee/date, company/status, and approver/status queries. Use foreign keys for actors and retain display snapshots only where audit requirements demand them.

If the shared `leave_requests` table remains, centralize WFH scoping in a model scope or service; do not repeat a mutable name comparison across controllers.

Prefer a `WorkFromHomePolicy`, dedicated Form Request classes, and a transactional workflow service over adding more rules directly to the controller. Dispatch domain events after successful transitions for notifications, audit history, and attendance integration.

## 7. Business Rules

- Calculate duration server-side using the employee calendar, timezone, weekends, holidays, and half-day rules.
- Keep WFH out of paid-leave entitlement and payslip leave-deduction calculations.
- Exclude WFH from generic leave creation, balance summaries, request lists, approvals, and reports unless the shared UI deliberately understands the WFH invariant.
- Validate requests against the applicable company policy at submission and again at approval.
- Treat date boundaries in the configured business timezone, not the server default.
- Require a reason/work plan when configured by policy.
- Never create policy/type rows from read or request paths. Seed or manage configuration explicitly.
- Wrap transitions and integrations in database transactions.
- Avoid N+1 queries and unbounded `get()` calls on reporting paths.

## 8. Expected Routes and Screens

Preserve current route names where practical, then add RESTful endpoints for:

```text
GET    /work-from-home/my-requests
GET    /work-from-home/requests/{request}/edit
PUT    /work-from-home/requests/{request}
POST   /work-from-home/requests/{request}/submit
POST   /work-from-home/requests/{request}/withdraw
POST   /work-from-home/requests/{request}/cancel
DELETE /work-from-home/requests/{request}
GET    /work-from-home/calendar
GET    /work-from-home/settings
PUT    /work-from-home/settings
GET    /work-from-home/reporting/export
```

Required screens are My Requests, request form/detail, team approvals, calendar/overview, reporting/export, and policy settings. Each list needs search, filters, pagination, empty states, and authorization-aware actions.

## 9. Testing Requirements

Create a focused `tests/Feature/WorkFromHomeManagementTest.php`. Cover:

- guest rejection and permission boundaries for employee, manager, HR, and admin;
- ownership and direct-report isolation, including cross-company attempts;
- validation, overlap, policy limit, timezone, holiday, half-day, and duration cases;
- every valid and invalid state transition;
- concurrent/double approval protection;
- paid-leave balance remaining unchanged;
- attendance/calendar integration and notification dispatch;
- filters, pagination, exports, empty datasets, and non-WFH route-model records;
- database rollback when an integration or transition fails.

Use factories rather than hard-coded employee names. Run:

```bash
php artisan test --filter=WorkFromHome
php artisan test
./vendor/bin/pint --test
```

## 10. Definition of Done

A WFH change is complete only when backend authorization is enforced, transitions are validated, queries are scoped, migrations are reversible, feature tests cover success and denial paths, and affected documentation is updated. Include screenshots for UI changes and explicitly document any attendance, payroll, or notification side effects in the pull request.
