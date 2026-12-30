<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\WorkFromHomeDay;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class WorkFromHomePolicyService
{
    public const INTIMATION_MONTHLY_LIMIT = 2;

    public const APPROVAL_MONTHLY_LIMIT = 2;

    public const TOTAL_MONTHLY_LIMIT = 4;

    public const PRIOR_APPROVAL_LEAD_DAYS = 2;

    public function __construct(private readonly AbsenceDeductionService $absenceDeduction) {}

    /**
     * @param  array<int, string|null>|null  $specificDates
     * @return array<int, string>
     */
    public function expandDates(?array $specificDates, ?string $fromDate, ?string $toDate): array
    {
        $filtered = array_values(array_filter(
            $specificDates ?? [],
            fn ($value): bool => is_string($value) && trim($value) !== ''
        ));

        if ($filtered !== []) {
            if (count($filtered) > 31) {
                throw ValidationException::withMessages([
                    'specific_dates' => 'Work From Home requests cannot exceed 31 dates.',
                ]);
            }

            $dates = array_map(
                fn (string $date): string => Carbon::parse(trim($date))->toDateString(),
                $filtered
            );
            $dates = array_values(array_unique($dates));
            sort($dates);

            $weekendDates = array_values(array_filter(
                $dates,
                fn (string $date): bool => Carbon::parse($date)->isWeekend()
            ));

            if ($weekendDates !== []) {
                throw ValidationException::withMessages([
                    'from_date' => 'Work From Home requests exclude Saturdays and Sundays. Please remove weekend date(s): '.implode(', ', $weekendDates).'.',
                ]);
            }

            return $dates;
        }

        if (! $fromDate || ! $toDate) {
            return [];
        }

        $start = Carbon::parse($fromDate)->startOfDay();
        $end = Carbon::parse($toDate)->startOfDay();

        if ($end->lt($start)) {
            return [];
        }

        if ($start->diffInDays($end) > 31) {
            throw ValidationException::withMessages([
                'to_date' => 'Work From Home date range cannot exceed 31 days.',
            ]);
        }

        $dates = [];
        $cursor = $start->copy();
        while ($cursor->lte($end)) {
            if (! $cursor->isWeekend()) {
                $dates[] = $cursor->toDateString();
            }
            $cursor->addDay();
        }

        return $dates;
    }

    public function activeDaysInMonth(Employee $employee, string $billingMonth, ?LeaveRequest $excluding = null): int
    {
        return WorkFromHomeDay::query()
            ->where('employee_id', $employee->id)
            ->where('billing_month', $billingMonth)
            ->whereIn('status', ['intimated', 'to_approve', 'approved'])
            ->when($excluding, fn (Builder $query) => $query->where('leave_request_id', '!=', $excluding->id))
            ->count();
    }

    public function quotaSummary(Employee $employee, string $billingMonth, ?LeaveRequest $excluding = null): array
    {
        $activeDays = WorkFromHomeDay::query()
            ->where('employee_id', $employee->id)
            ->where('billing_month', $billingMonth)
            ->whereIn('status', ['intimated', 'to_approve', 'approved'])
            ->when($excluding, fn (Builder $query) => $query->where('leave_request_id', '!=', $excluding->id))
            ->get();

        $usedTotal = $activeDays->count();
        $intimationUsed = $activeDays->where('tier', 'intimation')->count();
        $approvalUsed = $activeDays->where('tier', 'sr_manager_approval')->count();
        $totalRemaining = max(0, self::TOTAL_MONTHLY_LIMIT - $usedTotal);

        return [
            'month' => $billingMonth,
            'used_total' => $usedTotal,
            'intimation_used' => $intimationUsed,
            'intimation_remaining' => min($totalRemaining, max(0, self::INTIMATION_MONTHLY_LIMIT - $intimationUsed)),
            'approval_used' => $approvalUsed,
            'approval_remaining' => min($totalRemaining, max(0, self::APPROVAL_MONTHLY_LIMIT - $approvalUsed)),
            'total_remaining' => $totalRemaining,
            'monthly_limit' => self::TOTAL_MONTHLY_LIMIT,
        ];
    }

    /**
     * @param  array<int, string>  $dates
     */
    public function evaluateForSubmission(
        Employee $employee,
        array $dates,
        CarbonInterface $appliedAt,
        ?LeaveRequest $excluding = null
    ): array {
        $normalizedDates = $this->expandDates($dates, null, null);
        if ($normalizedDates === []) {
            throw ValidationException::withMessages([
                'from_date' => 'Please select at least one Work From Home date.',
            ]);
        }

        $employee->loadMissing('workInformation');
        $reportingManagerId = $employee->workInformation?->reporting_manager_id;
        $timezone = $this->resolveTimezone($employee);
        $appliedLocalDay = $appliedAt->copy()->timezone($timezone)->startOfDay();

        $byMonth = collect($normalizedDates)->groupBy(fn (string $date): string => substr($date, 0, 7));
        $evaluatedDays = [];
        $hasApprovalTier = false;

        foreach ($byMonth as $month => $monthDates) {
            $existing = $this->activeDaysInMonth($employee, $month, $excluding);
            if ($existing + $monthDates->count() > self::TOTAL_MONTHLY_LIMIT) {
                throw ValidationException::withMessages([
                    'from_date' => "More than 4 Work From Home days in {$month} are not entertained or approved.",
                ]);
            }

            $slot = $existing;
            foreach ($monthDates as $dateStr) {
                $slot++;
                if ($slot <= self::INTIMATION_MONTHLY_LIMIT) {
                    $tier = 'intimation';
                } else {
                    $tier = 'sr_manager_approval';
                    $hasApprovalTier = true;

                    if (! $reportingManagerId) {
                        throw ValidationException::withMessages([
                            'employee_id' => 'A reporting Sr. Manager must be assigned before requesting more than 2 Work From Home days in a month.',
                        ]);
                    }

                    $targetDate = Carbon::parse($dateStr, $timezone)->startOfDay();
                    $leadWorkingDays = $this->workingDaysBetween($appliedLocalDay, $targetDate);
                    if ($leadWorkingDays < self::PRIOR_APPROVAL_LEAD_DAYS) {
                        throw ValidationException::withMessages([
                            'from_date' => "WFH days 3-4 in {$month} require prior Sr.Manager approval requested at least 2 working days before {$dateStr}.",
                        ]);
                    }
                }

                $evaluatedDays[] = [
                    'wfh_date' => $dateStr,
                    'billing_month' => $month,
                    'tier' => $tier,
                    'sr_manager_id' => $reportingManagerId,
                ];
            }
        }

        $wfhTier = $hasApprovalTier ? 'sr_manager_approval' : 'intimation';
        $requestStatus = $hasApprovalTier ? 'to_approve' : 'approved';
        $dayStatus = $hasApprovalTier ? 'to_approve' : 'intimated';

        return [
            'dates' => $normalizedDates,
            'wfh_tier' => $wfhTier,
            'request_status' => $requestStatus,
            'day_status' => $dayStatus,
            'intimated_to_employee_id' => $wfhTier === 'intimation' ? $reportingManagerId : null,
            'intimated_at' => $wfhTier === 'intimation' ? $appliedAt : null,
            'sr_manager_id' => $reportingManagerId,
            'days' => $evaluatedDays,
        ];
    }

    /**
     * @param  array<int, string>  $dates
     * @return array<int, string>
     */
    public function enforceMonthlyQuota(Employee $employee, array $dates, ?LeaveRequest $excluding = null): array
    {
        $normalizedDates = $this->expandDates($dates, null, null);
        if ($normalizedDates === []) {
            throw ValidationException::withMessages([
                'from_date' => 'Please select at least one Work From Home date.',
            ]);
        }

        $byMonth = collect($normalizedDates)->groupBy(fn (string $date): string => substr($date, 0, 7));
        foreach ($byMonth as $month => $monthDates) {
            $existing = $this->activeDaysInMonth($employee, $month, $excluding);
            if ($existing + $monthDates->count() > self::TOTAL_MONTHLY_LIMIT) {
                throw ValidationException::withMessages([
                    'from_date' => "More than 4 Work From Home days in {$month} are not entertained or approved.",
                ]);
            }
        }

        return $normalizedDates;
    }

    /**
     * @param  array<int, string>  $dates
     */
    public function evaluateForPendingUpdate(
        Employee $employee,
        array $dates,
        CarbonInterface $now,
        LeaveRequest $existing
    ): array {
        $normalizedDates = $this->enforceMonthlyQuota($employee, $dates, $existing);

        $employee->loadMissing('workInformation');
        $reportingManagerId = $employee->workInformation?->reporting_manager_id;
        $timezone = $this->resolveTimezone($employee);

        $existingDates = is_array($existing->requested_dates) && $existing->requested_dates !== []
            ? array_values(array_map(fn ($d): string => Carbon::parse((string) $d)->toDateString(), $existing->requested_dates))
            : $this->expandDates(null, $existing->from_date?->toDateString(), $existing->to_date?->toDateString());
        $originalAppliedAt = $existing->requested_at ?? $now;

        $byMonth = collect($normalizedDates)->groupBy(fn (string $date): string => substr($date, 0, 7));
        $evaluatedDays = [];
        $hasApprovalTier = false;

        foreach ($byMonth as $month => $monthDates) {
            $slot = $this->activeDaysInMonth($employee, $month, $existing);
            foreach ($monthDates as $dateStr) {
                $slot++;
                if ($slot <= self::INTIMATION_MONTHLY_LIMIT) {
                    $tier = 'intimation';
                } else {
                    $tier = 'sr_manager_approval';
                    $hasApprovalTier = true;

                    if (! $reportingManagerId) {
                        throw ValidationException::withMessages([
                            'employee_id' => 'A reporting Sr. Manager must be assigned before requesting more than 2 Work From Home days in a month.',
                        ]);
                    }

                    $referenceTime = in_array($dateStr, $existingDates, true) ? $originalAppliedAt : $now;
                    $referenceLocalDay = $referenceTime->copy()->timezone($timezone)->startOfDay();
                    $targetDate = Carbon::parse($dateStr, $timezone)->startOfDay();
                    $leadWorkingDays = $this->workingDaysBetween($referenceLocalDay, $targetDate);
                    if ($leadWorkingDays < self::PRIOR_APPROVAL_LEAD_DAYS) {
                        throw ValidationException::withMessages([
                            'from_date' => "WFH days 3-4 in {$month} require prior Sr.Manager approval requested at least 2 working days before {$dateStr}.",
                        ]);
                    }
                }

                $evaluatedDays[] = [
                    'wfh_date' => $dateStr,
                    'billing_month' => $month,
                    'tier' => $tier,
                    'sr_manager_id' => $reportingManagerId,
                ];
            }
        }

        return [
            'dates' => $normalizedDates,
            'wfh_tier' => $hasApprovalTier ? 'sr_manager_approval' : 'intimation',
            'days' => $evaluatedDays,
        ];
    }

    /**
     * Build day definitions for draft or refused edits without enforcing lead-time restrictions.
     *
     * @param  array<int, string>  $dates
     * @return array<int, array{wfh_date: string, billing_month: string, tier: string, sr_manager_id: int|null}>
     */
    public function buildDraftDays(Employee $employee, array $dates, ?LeaveRequest $excluding = null): array
    {
        $normalizedDates = $this->expandDates($dates, null, null);
        $employee->loadMissing('workInformation');
        $reportingManagerId = $employee->workInformation?->reporting_manager_id;

        $byMonth = collect($normalizedDates)->groupBy(fn (string $date): string => substr($date, 0, 7));
        $days = [];

        foreach ($byMonth as $month => $monthDates) {
            $slot = $this->activeDaysInMonth($employee, $month, $excluding);
            foreach ($monthDates as $dateStr) {
                $slot++;
                $days[] = [
                    'wfh_date' => $dateStr,
                    'billing_month' => $month,
                    'tier' => $slot <= self::INTIMATION_MONTHLY_LIMIT ? 'intimation' : 'sr_manager_approval',
                    'sr_manager_id' => $reportingManagerId,
                ];
            }
        }

        return $days;
    }

    public function validateBeforeApproval(LeaveRequest $request, CarbonInterface $approvedAt): void
    {
        $request->loadMissing('employee.workInformation', 'wfhDays');
        $employee = $request->employee;
        if (! $employee) {
            throw ValidationException::withMessages(['employee_id' => 'Employee not found for this Work From Home request.']);
        }

        /** @var Collection<int, object> $days */
        $days = $request->wfhDays;
        if ($days->isEmpty()) {
            $expanded = $this->expandDates(
                $request->requested_dates,
                $request->from_date?->toDateString(),
                $request->to_date?->toDateString()
            );
            $days = collect($this->buildDraftDays($employee, $expanded, $request))
                ->map(fn (array $item): object => (object) $item);
        }

        $byMonth = $days->groupBy(fn (object $day): string => (string) $day->billing_month);
        foreach ($byMonth as $month => $monthDays) {
            $existingOther = $this->activeDaysInMonth($employee, $month, $request);
            if ($existingOther + $monthDays->count() > self::TOTAL_MONTHLY_LIMIT) {
                throw ValidationException::withMessages([
                    'status' => "More than 4 Work From Home days in {$month} are not entertained or approved.",
                ]);
            }
        }

        $timezone = $this->resolveTimezone($employee);
        $approvedLocalDay = $approvedAt->copy()->timezone($timezone)->startOfDay();

        foreach ($days as $day) {
            if ($day->tier === 'sr_manager_approval') {
                $wfhDate = Carbon::parse($day->wfh_date, $timezone)->startOfDay();
                if (! $approvedLocalDay->lt($wfhDate)) {
                    throw ValidationException::withMessages([
                        'status' => "Sr. Manager approval must occur strictly prior to the WFH date ({$wfhDate->toDateString()}).",
                    ]);
                }
            }
        }
    }

    /**
     * @param  array<int, array{wfh_date: string, billing_month: string, tier: string, sr_manager_id: int|null}>|null  $evaluatedDays
     */
    public function syncDaysForRequest(
        LeaveRequest $request,
        string $dayStatus,
        ?int $approvedByUserId = null,
        ?array $evaluatedDays = null,
        ?CarbonInterface $appliedAt = null
    ): void {
        $request->loadMissing('employee.workInformation');

        if ($evaluatedDays !== null) {
            $request->wfhDays()->delete();

            $timestamp = $appliedAt ?? $request->requested_at ?? now();
            foreach ($evaluatedDays as $day) {
                WorkFromHomeDay::create([
                    'leave_request_id' => $request->id,
                    'employee_id' => $request->employee_id,
                    'wfh_date' => $day['wfh_date'],
                    'billing_month' => $day['billing_month'],
                    'tier' => $day['tier'],
                    'status' => $dayStatus,
                    'sr_manager_id' => $day['sr_manager_id'],
                    'applied_at' => in_array($dayStatus, ['intimated', 'to_approve', 'approved'], true) ? $timestamp : null,
                    'approved_at' => $dayStatus === 'approved' ? now() : null,
                    'approved_by' => $dayStatus === 'approved' ? $approvedByUserId : null,
                ]);
            }

            return;
        }

        if (! $request->wfhDays()->exists() && $request->employee) {
            $dates = $this->expandDates(
                $request->requested_dates,
                $request->from_date?->toDateString(),
                $request->to_date?->toDateString()
            );
            $fallbackDays = $this->buildDraftDays($request->employee, $dates, $request);
            $this->syncDaysForRequest($request, $dayStatus, $approvedByUserId, $fallbackDays, $appliedAt);

            return;
        }

        $updates = ['status' => $dayStatus];
        if ($dayStatus === 'approved') {
            $updates['approved_at'] = now();
            $updates['approved_by'] = $approvedByUserId;
        } elseif (in_array($dayStatus, ['draft', 'refused', 'cancelled'], true)) {
            $updates['approved_at'] = null;
            $updates['approved_by'] = null;
        }

        $request->wfhDays()->update($updates);
    }

    /**
     * @param  array<int, array{wfh_date: string, billing_month: string, tier: string, sr_manager_id: int|null}>  $evaluatedDays
     */
    public function syncApprovedDaysForRequest(
        LeaveRequest $request,
        array $evaluatedDays,
        ?int $approvedByUserId = null,
        ?CarbonInterface $appliedAt = null,
        ?CarbonInterface $approvedAt = null
    ): void {
        $request->loadMissing('employee.workInformation');
        $request->wfhDays()->delete();

        $appliedTimestamp = $appliedAt ?? $request->requested_at ?? now();
        $approvedTimestamp = $approvedAt ?? $request->approved_at ?? now();

        foreach ($evaluatedDays as $day) {
            $isApprovalTier = ($day['tier'] ?? 'intimation') === 'sr_manager_approval';

            WorkFromHomeDay::create([
                'leave_request_id' => $request->id,
                'employee_id' => $request->employee_id,
                'wfh_date' => $day['wfh_date'],
                'billing_month' => $day['billing_month'],
                'tier' => $day['tier'],
                'status' => $isApprovalTier ? 'approved' : 'intimated',
                'sr_manager_id' => $day['sr_manager_id'],
                'applied_at' => $appliedTimestamp,
                'approved_at' => $isApprovalTier ? $approvedTimestamp : null,
                'approved_by' => $isApprovalTier ? $approvedByUserId : null,
            ]);
        }
    }

    public function recordExcessAbsence(Employee $employee, CarbonInterface $date, ?string $reason = null): array
    {
        return $this->absenceDeduction->applyLeaveOrSalaryDebit(
            $employee,
            $date,
            1.0,
            'wfh_excess',
            "wfh_excess:{$employee->id}:{$date->toDateString()}",
            $reason ?: "Unapproved excess WFH / office absence on {$date->toDateString()}"
        );
    }

    public function workingDaysBetween(CarbonInterface $fromDay, CarbonInterface $toDay): int
    {
        $start = $fromDay->copy()->startOfDay();
        $end = $toDay->copy()->startOfDay();

        if ($end->lte($start)) {
            return 0;
        }

        $workingDays = 0;
        $cursor = $start->copy()->addDay();
        while ($cursor->lte($end)) {
            if (! $cursor->isWeekend()) {
                $workingDays++;
            }
            $cursor->addDay();
        }

        return $workingDays;
    }

    private function resolveTimezone(Employee $employee): string
    {
        $employee->loadMissing('workInformation');
        $timezone = $employee->workInformation?->timezone;

        if (is_string($timezone) && trim($timezone) !== '') {
            return trim($timezone);
        }

        $appTimezone = config('app.timezone', 'Asia/Kolkata');

        return is_string($appTimezone) && trim($appTimezone) !== '' ? trim($appTimezone) : 'Asia/Kolkata';
    }
}
