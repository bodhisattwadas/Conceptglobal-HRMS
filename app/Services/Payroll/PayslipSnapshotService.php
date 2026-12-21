<?php

namespace App\Services\Payroll;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeLoanInstallment;
use App\Models\LeaveDeduction;
use App\Models\LeaveRequest;
use App\Models\LeaveSetting;
use App\Models\LoanSetting;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\PayrollReimbursement;
use App\Models\PayrollSetting;
use App\Models\Timesheet;
use App\Services\LeaveBalanceService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PayslipSnapshotService
{
    public function __construct(
        private readonly AmountInWordsService $words,
        private readonly ?LeaveBalanceService $leaveBalance = null,
        private readonly ?EmployeeSalaryResolver $salaryResolver = null,
    ) {}

    public function build(PayrollPayslip $payslip): array
    {
        $employee = $payslip->employee->loadMissing('workInformation.jobPosition', 'workInformation.company', 'bankDetail');
        $from = $payslip->date_from;
        $to = $payslip->date_to;
        $month = $from?->format('M-Y') ?? '';
        $settings = $this->payrollSettings();
        $currencyCode = strtoupper(trim((string) ($settings->default_currency_code ?: 'INR')));
        $currencySymbol = $this->currencySymbol($currencyCode);

        $components = $this->salaryRuleComponents($employee, $from, $to, $payslip);
        $earnings = $components['earnings'];
        $deductions = $components['deductions'];
        $employer = $components['employer_contributions'];
        $attendance = $this->attendance($employee, $from, $to, $payslip, $settings);

        $gross = $this->sum($earnings);
        $deductionTotal = $this->sum($deductions);
        $netPay = round($gross - $deductionTotal, 2);
        $employerContribution = $this->sum(array_slice($employer, 1));
        $totalCtc = round($gross + $employerContribution, 2);
        $rollingPaid = $this->rollingPaidSummary($payslip, $earnings, $deductions, $from, $to);
        $configurationMissing = (bool) ($components['configuration_missing'] ?? false);

        return [
            'company' => $this->companyHeader($employee),
            'currency' => [
                'code' => $currencyCode,
                'symbol' => $currencySymbol,
            ],
            'employee' => $this->employeeDetails($employee),
            'period' => [
                'title' => 'Pay Slip For the Month of '.$month,
                'from' => $from?->format('d/m/Y') ?? '',
                'to' => $to?->format('d/m/Y') ?? '',
                'fy_heading' => $rollingPaid['heading'],
            ],
            'attendance' => $attendance,
            'leave_rows' => $this->leaveRows($employee, $from, $to),
            'earnings' => $earnings,
            'deductions' => $deductions,
            'employer_contributions' => $employer,
            'miscellaneous' => [
                ['label' => 'MONTHLY CTC', 'amount' => $totalCtc],
                ['label' => 'NET PAY OUT', 'amount' => $netPay],
            ],
            'totals' => [
                'gross_earnings' => $gross,
                'total_deductions' => $deductionTotal,
                'net_pay' => $netPay,
                'net_pay_words' => $this->words->convert($netPay),
                'employer_contribution' => $employerContribution,
                'total_ctc' => $totalCtc,
                'total_ctc_words' => $this->words->convert($totalCtc),
            ],
            'ytd_earnings' => $rollingPaid['earnings'],
            'ytd_deductions' => $rollingPaid['deductions'],
            'ytd_totals' => $rollingPaid['totals'],
            'integrated' => $components['integrated'] ?? [
                'reimbursement_ids' => [],
                'loan_installment_ids' => [],
                'loan_installments' => [],
            ],
            'meta' => [
                'configuration_missing' => $configurationMissing,
                'timesheet_hours' => $attendance['Timesheet Hours'] ?? null,
            ],
            'warnings' => $configurationMissing ? [
                'configuration_missing' => true,
                'message' => 'No active salary structure or salary rules configured.',
            ] : [
                'configuration_missing' => false,
            ],
            'footer' => 'This is a computer generated payslip, does not require signature.',
        ];
    }

    public function persist(PayrollPayslip $payslip): PayrollPayslip
    {
        return DB::transaction(function () use ($payslip): PayrollPayslip {
            $payslip->loadMissing('employee.workInformation.jobPosition', 'employee.workInformation.company', 'employee.bankDetail');
            $snapshot = $this->build($payslip);

            $payslip->forceFill([
                'gross_earnings' => $snapshot['totals']['gross_earnings'],
                'total_deductions' => $snapshot['totals']['total_deductions'],
                'net_pay' => $snapshot['totals']['net_pay'],
                'employer_contribution' => $snapshot['totals']['employer_contribution'],
                'total_ctc' => $snapshot['totals']['total_ctc'],
                'calculation_snapshot' => $snapshot,
                'calculated_at' => now(),
            ])->save();

            $unlinkedDeductions = PayrollDeduction::query()
                ->where('employee_id', $payslip->employee_id)
                ->whereNull('payroll_payslip_id')
                ->where('status', 'pending');

            if ($payslip->date_from && $payslip->date_to) {
                $unlinkedDeductions
                    ->whereDate('deduction_date', '>=', $payslip->date_from->toDateString())
                    ->whereDate('deduction_date', '<=', $payslip->date_to->toDateString());
            }

            $unlinkedDeductions->update([
                'payroll_payslip_id' => $payslip->id,
            ]);

            return $payslip;
        });
    }

    public function generateUniqueReference(): string
    {
        $existingReferences = PayrollPayslip::query()
            ->lockForUpdate()
            ->pluck('reference')
            ->flip();

        $nextSequence = ((int) PayrollPayslip::query()->max('id')) + 1;

        do {
            $reference = 'SLIP'.str_pad((string) $nextSequence, 4, '0', STR_PAD_LEFT);
            $nextSequence++;
        } while ($existingReferences->has($reference));

        return $reference;
    }

    public function applyManualEdits(PayrollPayslip $payslip, array $input, bool $datesChanged = false, bool $employeeChanged = false): PayrollPayslip
    {
        return DB::transaction(function () use ($payslip, $input, $datesChanged, $employeeChanged): PayrollPayslip {
            $payslip->loadMissing('employee.workInformation.jobPosition', 'employee.workInformation.company', 'employee.bankDetail');

            $from = $payslip->date_from;
            $to = $payslip->date_to;
            $month = $from?->format('M-Y') ?? '';

            if (! is_array($payslip->calculation_snapshot)) {
                $snapshot = $this->build($payslip);
            } else {
                $snapshot = $payslip->calculation_snapshot;

                $leaveRowsSubmitted = filter_var($input['leave_rows_submitted'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if ($datesChanged && ! $leaveRowsSubmitted && ! array_key_exists('leave_rows', $input)) {
                    $snapshot['leave_rows'] = $this->leaveRows($payslip->employee, $from, $to);
                }

                $employeeDetailsManual = filter_var($input['employee_details_manual'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if ($employeeChanged && ! $employeeDetailsManual) {
                    $snapshot['employee'] = $this->employeeDetails($payslip->employee);
                }
            }

            // Company header
            if (array_key_exists('company', $input) && is_array($input['company'])) {
                $freshCompany = $this->companyHeader($payslip->employee);
                $company = array_merge($freshCompany, (array) ($snapshot['company'] ?? []));

                if (array_key_exists('name', $input['company'])) {
                    $company['name'] = trim((string) ($input['company']['name'] ?? ''));
                }
                if (array_key_exists('address', $input['company'])) {
                    $company['address'] = trim((string) ($input['company']['address'] ?? ''));
                }
                if (array_key_exists('logo_text', $input['company'])) {
                    $company['logo_text'] = trim((string) ($input['company']['logo_text'] ?? ''));
                }

                $useTextLogo = filter_var($input['company']['use_text_logo'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $company['use_text_logo'] = $useTextLogo;

                if ($useTextLogo) {
                    $company['logo_data_uri'] = null;
                    $company['logo_file'] = null;
                } else {
                    $company['logo_data_uri'] = $freshCompany['logo_data_uri'];
                    $company['logo_file'] = $freshCompany['logo_file'];
                }

                $snapshot['company'] = $company;
            } elseif ($employeeChanged) {
                $snapshot['company'] = $this->companyHeader($payslip->employee);
            }

            // Currency
            if (array_key_exists('currency', $input) && is_array($input['currency'])) {
                $existingCurrency = (array) ($snapshot['currency'] ?? []);
                $code = strtoupper(trim((string) ($input['currency']['code'] ?? ($existingCurrency['code'] ?? 'INR')))) ?: 'INR';
                $symbol = trim((string) ($input['currency']['symbol'] ?? ''));
                if ($symbol === '') {
                    $symbol = $this->currencySymbol($code);
                }
                $snapshot['currency'] = [
                    'code' => $code,
                    'symbol' => $symbol,
                ];
            }

            // Period metadata
            $existingPeriod = (array) ($snapshot['period'] ?? []);
            if (array_key_exists('period', $input) && is_array($input['period'])) {
                $periodInput = $input['period'];
                $period = array_merge($existingPeriod, [
                    'title' => array_key_exists('title', $periodInput)
                        ? trim((string) ($periodInput['title'] ?? ''))
                        : ($existingPeriod['title'] ?? ('Pay Slip For the Month of '.$month)),
                    'from' => array_key_exists('from', $periodInput)
                        ? trim((string) ($periodInput['from'] ?? ''))
                        : ($existingPeriod['from'] ?? ($from?->format('d/m/Y') ?? '')),
                    'to' => array_key_exists('to', $periodInput)
                        ? trim((string) ($periodInput['to'] ?? ''))
                        : ($existingPeriod['to'] ?? ($to?->format('d/m/Y') ?? '')),
                ]);

                if (array_key_exists('fy_heading', $periodInput)) {
                    $period['fy_heading'] = trim((string) ($periodInput['fy_heading'] ?? ''));
                }

                $snapshot['period'] = $period;
            } else {
                $snapshot['period'] = array_merge($existingPeriod, [
                    'title' => 'Pay Slip For the Month of '.$month,
                    'from' => $from?->format('d/m/Y') ?? '',
                    'to' => $to?->format('d/m/Y') ?? '',
                ]);
            }

            // Employee details snapshot (left & right columns)
            $employeeDetailsManual = filter_var($input['employee_details_manual'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if (
                array_key_exists('employee_details', $input)
                && is_array($input['employee_details'])
                && (! $employeeChanged || $employeeDetailsManual || ! array_key_exists('employee_details_manual', $input))
            ) {
                $empDetails = (array) ($snapshot['employee'] ?? ['left' => [], 'right' => []]);
                foreach (['left', 'right'] as $side) {
                    if (isset($input['employee_details'][$side]) && is_array($input['employee_details'][$side])) {
                        $sideValues = [];
                        foreach ($input['employee_details'][$side] as $label => $value) {
                            $cleanLabel = trim((string) $label);
                            if ($cleanLabel === '') {
                                continue;
                            }
                            $sideValues[$cleanLabel] = trim((string) ($value ?? ''));
                        }
                        $empDetails[$side] = $sideValues;
                    }
                }
                $snapshot['employee'] = $empDetails;
            }

            $componentsSubmitted = filter_var($input['components_submitted'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $earningsReplaced = $componentsSubmitted || array_key_exists('earnings', $input);
            $deductionsReplaced = $componentsSubmitted || array_key_exists('deductions', $input);
            $employerReplaced = $componentsSubmitted || array_key_exists('employer_contributions', $input);

            $earnings = $earningsReplaced
                ? $this->normalizeComponentRows((array) ($input['earnings'] ?? []))
                : $this->normalizeComponentRows((array) ($snapshot['earnings'] ?? []));

            $deductions = $deductionsReplaced
                ? $this->normalizeComponentRows((array) ($input['deductions'] ?? []))
                : $this->normalizeComponentRows((array) ($snapshot['deductions'] ?? []));

            $rawEmployer = $employerReplaced
                ? $this->normalizeComponentRows((array) ($input['employer_contributions'] ?? []))
                : $this->normalizeComponentRows((array) ($snapshot['employer_contributions'] ?? []));

            $employerItems = array_values(array_filter(
                $rawEmployer,
                fn (array $row): bool => strtoupper(trim((string) ($row['name'] ?? ''))) !== 'GROSS EARNING'
            ));

            $computedGrossEarnings = $this->sum($earnings);
            $computedEmployerContribution = $this->sum($employerItems);
            $employerContributions = array_merge(
                [['name' => 'GROSS EARNING', 'amount' => $computedGrossEarnings]],
                $employerItems
            );

            $attendance = (array) ($snapshot['attendance'] ?? []);
            if (array_key_exists('attendance', $input) && is_array($input['attendance'])) {
                foreach ($input['attendance'] as $key => $value) {
                    if ($value === null || $value === '') {
                        if ((string) $key === 'Timesheet Hours') {
                            unset($attendance['Timesheet Hours']);
                        }

                        continue;
                    }

                    $attendance[(string) $key] = round((float) $value, 2);
                }
            }

            // Leave Summary rows
            $leaveRowsSubmitted = filter_var($input['leave_rows_submitted'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if ($leaveRowsSubmitted || array_key_exists('leave_rows', $input)) {
                $snapshot['leave_rows'] = $this->normalizeLeaveRows((array) ($input['leave_rows'] ?? []));
            }

            if ($datesChanged && $payslip->exists && $from && $to) {
                PayrollDeduction::query()
                    ->where('payroll_payslip_id', $payslip->id)
                    ->where('status', 'pending')
                    ->where(function ($query) use ($from, $to): void {
                        $query->whereDate('deduction_date', '<', $from->toDateString())
                            ->orWhereDate('deduction_date', '>', $to->toDateString());
                    })
                    ->update([
                        'payroll_payslip_id' => null,
                    ]);
            }

            $hasSalaryDebit = collect($deductions)->contains(
                fn (array $row): bool => strtoupper(trim((string) ($row['name'] ?? ''))) === 'LEAVE EXHAUSTION / SALARY DEBIT'
                    && (float) ($row['amount'] ?? 0) > 0
            );

            if ($payslip->exists) {
                if ($deductionsReplaced && ! $hasSalaryDebit) {
                    PayrollDeduction::query()
                        ->where('payroll_payslip_id', $payslip->id)
                        ->where('status', 'pending')
                        ->update([
                            'payroll_payslip_id' => null,
                        ]);
                } elseif ($hasSalaryDebit) {
                    $unlinkedDeductions = PayrollDeduction::query()
                        ->where('employee_id', $payslip->employee_id)
                        ->whereNull('payroll_payslip_id')
                        ->where('status', 'pending');

                    if ($from && $to) {
                        $unlinkedDeductions
                            ->whereDate('deduction_date', '>=', $from->toDateString())
                            ->whereDate('deduction_date', '<=', $to->toDateString());
                    }

                    $unlinkedDeductions->update([
                        'payroll_payslip_id' => $payslip->id,
                    ]);
                }
            }

            $integrated = (array) ($snapshot['integrated'] ?? [
                'reimbursement_ids' => [],
                'loan_installment_ids' => [],
                'loan_installments' => [],
            ]);

            if ($earningsReplaced) {
                $hasReimbursement = collect($earnings)->contains(
                    fn (array $row): bool => strtoupper(trim((string) ($row['name'] ?? ''))) === 'REIMBURSEMENTS'
                        && (float) ($row['amount'] ?? 0) > 0
                );

                if (! $hasReimbursement) {
                    $integrated['reimbursement_ids'] = [];
                }
            }

            if ($deductionsReplaced) {
                $hasLoanRecovery = collect($deductions)->contains(
                    fn (array $row): bool => strtoupper(trim((string) ($row['name'] ?? ''))) === 'LOAN RECOVERY'
                        && (float) ($row['amount'] ?? 0) > 0
                );

                if (! $hasLoanRecovery) {
                    $integrated['loan_installment_ids'] = [];
                    $integrated['loan_installments'] = [];
                }
            }

            $computedTotalDeductions = $this->sum($deductions);
            $computedNetPay = round($computedGrossEarnings - $computedTotalDeductions, 2);
            $computedTotalCtc = round($computedGrossEarnings + $computedEmployerContribution, 2);

            $grossEarnings = $this->resolveManualNumericTotal($input, 'totals', 'gross_earnings', $computedGrossEarnings);
            $totalDeductions = $this->resolveManualNumericTotal($input, 'totals', 'total_deductions', $computedTotalDeductions);
            $netPay = $this->resolveManualNumericTotal($input, 'totals', 'net_pay', round($grossEarnings - $totalDeductions, 2));
            $employerContribution = $this->resolveManualNumericTotal($input, 'totals', 'employer_contribution', $computedEmployerContribution);
            $totalCtc = $this->resolveManualNumericTotal($input, 'totals', 'total_ctc', round($grossEarnings + $employerContribution, 2));
            $netPayWords = $this->resolveManualTextTotal($input, 'totals', 'net_pay_words', $this->words->convert($netPay));
            $totalCtcWords = $this->resolveManualTextTotal($input, 'totals', 'total_ctc_words', $this->words->convert($totalCtc));

            $employerContributions[0]['amount'] = $grossEarnings;

            // Miscellaneous Information
            $miscSubmitted = filter_var($input['miscellaneous_submitted'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $miscManual = filter_var($input['miscellaneous_manual'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if (($miscSubmitted || array_key_exists('miscellaneous', $input)) && ($miscManual || ! array_key_exists('miscellaneous_manual', $input))) {
                $miscellaneous = $this->normalizeMiscellaneousRows((array) ($input['miscellaneous'] ?? []));
                $isMiscManual = true;
            } else {
                $miscellaneous = [
                    ['label' => 'MONTHLY CTC', 'amount' => $totalCtc],
                    ['label' => 'NET PAY OUT', 'amount' => $netPay],
                ];
                $isMiscManual = false;
            }

            // Year-to-Date Summary
            $ytdSubmitted = filter_var($input['ytd_submitted'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $ytdManual = filter_var($input['ytd_manual'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if (
                ($ytdSubmitted || array_key_exists('ytd_earnings', $input) || array_key_exists('ytd_deductions', $input) || array_key_exists('ytd_totals', $input))
                && ($ytdManual || ! array_key_exists('ytd_manual', $input))
            ) {
                $ytdEarnings = array_key_exists('ytd_earnings', $input) || $ytdSubmitted
                    ? $this->normalizeComponentRows((array) ($input['ytd_earnings'] ?? []))
                    : $this->normalizeComponentRows((array) ($snapshot['ytd_earnings'] ?? []));
                $ytdDeductions = array_key_exists('ytd_deductions', $input) || $ytdSubmitted
                    ? $this->normalizeComponentRows((array) ($input['ytd_deductions'] ?? []))
                    : $this->normalizeComponentRows((array) ($snapshot['ytd_deductions'] ?? []));

                $computedYtdGross = $this->sum($ytdEarnings);
                $computedYtdDed = $this->sum($ytdDeductions);
                $ytdGrossEarnings = $this->resolveManualNumericTotal($input, 'ytd_totals', 'gross_earnings', $computedYtdGross, 'ytd_totals_manual', 'ytd_totals_baseline');
                $ytdGrossDeductions = $this->resolveManualNumericTotal($input, 'ytd_totals', 'gross_deductions', $computedYtdDed, 'ytd_totals_manual', 'ytd_totals_baseline');
                $ytdNetPay = $this->resolveManualNumericTotal($input, 'ytd_totals', 'net_pay', round($ytdGrossEarnings - $ytdGrossDeductions, 2), 'ytd_totals_manual', 'ytd_totals_baseline');
                $ytdNetPayWords = $this->resolveManualTextTotal($input, 'ytd_totals', 'net_pay_words', $this->words->convert($ytdNetPay), 'ytd_totals_manual', 'ytd_totals_baseline');

                $ytdTotals = [
                    'gross_earnings' => $ytdGrossEarnings,
                    'gross_deductions' => $ytdGrossDeductions,
                    'net_pay' => $ytdNetPay,
                    'net_pay_words' => $ytdNetPayWords,
                ];
                $isYtdManual = true;
            } else {
                $rollingPaid = $this->rollingPaidSummary($payslip, $earnings, $deductions, $from, $to);
                $ytdEarnings = $rollingPaid['earnings'];
                $ytdDeductions = $rollingPaid['deductions'];
                $ytdTotals = $rollingPaid['totals'];
                $fyHeadingSubmitted = trim((string) ($input['period']['fy_heading'] ?? ''));
                if ($fyHeadingSubmitted === '') {
                    $snapshot['period']['fy_heading'] = $rollingPaid['heading'];
                }
                $isYtdManual = false;
            }

            if (array_key_exists('footer', $input)) {
                $snapshot['footer'] = trim((string) ($input['footer'] ?? ''));
            }

            $snapshot['attendance'] = $attendance;
            $snapshot['earnings'] = $earnings;
            $snapshot['deductions'] = $deductions;
            $snapshot['employer_contributions'] = $employerContributions;
            $snapshot['miscellaneous'] = $miscellaneous;
            $snapshot['totals'] = [
                'gross_earnings' => $grossEarnings,
                'total_deductions' => $totalDeductions,
                'net_pay' => $netPay,
                'net_pay_words' => $netPayWords,
                'employer_contribution' => $employerContribution,
                'total_ctc' => $totalCtc,
                'total_ctc_words' => $totalCtcWords,
            ];
            $snapshot['ytd_earnings'] = $ytdEarnings;
            $snapshot['ytd_deductions'] = $ytdDeductions;
            $snapshot['ytd_totals'] = $ytdTotals;
            $snapshot['integrated'] = $integrated;

            $meta = (array) ($snapshot['meta'] ?? []);
            $meta['manual_override'] = true;
            $meta['miscellaneous_manual'] = $isMiscManual;
            $meta['ytd_manual'] = $isYtdManual;
            $meta['notes'] = $payslip->notes;
            $meta['timesheet_hours'] = $attendance['Timesheet Hours'] ?? null;
            $snapshot['meta'] = $meta;

            $attributes = [
                'gross_earnings' => $grossEarnings,
                'total_deductions' => $totalDeductions,
                'net_pay' => $netPay,
                'employer_contribution' => $employerContribution,
                'total_ctc' => $totalCtc,
                'calculation_snapshot' => $snapshot,
                'calculated_at' => now(),
            ];

            if ($payslip->status === 'draft') {
                $attributes['status'] = 'computed';
            }

            $payslip->forceFill($attributes)->save();

            return $payslip;
        });
    }

    public function resolveCompanyHeaderForSnapshot(PayrollPayslip $payslip, array $slip): array
    {
        $fresh = $this->companyHeader($payslip->employee);
        $stored = is_array($slip['company'] ?? null) ? $slip['company'] : [];

        if (! empty($slip['meta']['manual_override']) && $stored !== []) {
            $useTextLogo = ! empty($stored['use_text_logo']);

            return array_merge($fresh, [
                'name' => array_key_exists('name', $stored) ? (string) $stored['name'] : $fresh['name'],
                'address' => array_key_exists('address', $stored) ? (string) $stored['address'] : $fresh['address'],
                'logo_text' => array_key_exists('logo_text', $stored) ? (string) $stored['logo_text'] : $fresh['logo_text'],
                'use_text_logo' => $useTextLogo,
                'logo_file' => $useTextLogo ? null : $fresh['logo_file'],
                'logo_data_uri' => $useTextLogo ? null : $fresh['logo_data_uri'],
            ]);
        }

        return $fresh;
    }

    public function companyHeader(Employee $employee): array
    {
        $company = $employee->workInformation?->company;
        $name = $company?->name ?: config('app.name', 'Company');
        $address = $company?->address ?: collect([$company?->city, $company?->state, $company?->country, $company?->zip])->filter()->join(', ');

        $words = preg_split('/\s+/', trim($name)) ?: [];
        $initials = collect($words)
            ->filter()
            ->map(fn (string $word): string => strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', $word), 0, 1)))
            ->filter()
            ->implode('');
        $fallbackLetters = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $name));
        $logoText = substr($initials ?: $fallbackLetters, 0, 3) ?: 'CG';

        $rawLogoPath = $company?->logo_path;
        $logoFile = null;
        $logoDataUri = null;

        if (is_string($rawLogoPath) && $rawLogoPath !== '') {
            $normalizedLogoPath = ltrim(str_replace('\\', '/', $rawLogoPath), '/');

            if (! str_contains($normalizedLogoPath, '..') && Storage::disk('public')->exists($normalizedLogoPath)) {
                $diskRoot = realpath(Storage::disk('public')->path(''));
                $resolvedFile = realpath(Storage::disk('public')->path($normalizedLogoPath));

                if (
                    $diskRoot !== false
                    && $resolvedFile !== false
                    && str_starts_with($resolvedFile, rtrim($diskRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)
                ) {
                    $logoFile = $resolvedFile;
                    $contents = Storage::disk('public')->get($normalizedLogoPath);

                    if (is_string($contents) && $contents !== '') {
                        $mime = Storage::disk('public')->mimeType($normalizedLogoPath);
                        if (! is_string($mime) || $mime === '') {
                            $finfo = new \finfo(FILEINFO_MIME_TYPE);
                            $mime = $finfo->buffer($contents) ?: null;
                        }

                        if (is_string($mime) && in_array($mime, ['image/png', 'image/jpeg', 'image/jpg', 'image/gif', 'image/webp'], true)) {
                            $normalizedMime = $mime === 'image/jpg' ? 'image/jpeg' : $mime;
                            $logoDataUri = 'data:'.$normalizedMime.';base64,'.base64_encode($contents);
                        }
                    }
                }
            }
        }

        return [
            'name' => $name,
            'address' => $address,
            'logo_text' => $logoText,
            'logo_path' => $company?->logo_path,
            'logo_file' => $logoFile,
            'logo_data_uri' => $logoDataUri,
        ];
    }

    private function employeeDetails(Employee $employee): array
    {
        $info = $employee->additional_info ?? [];

        return [
            'left' => [
                'Employee Name' => $employee->full_name,
                "Father's Name" => $info['father_name'] ?? '',
                'PAN' => $info['pan_number'] ?? '',
                'PF A/c No' => $info['pf_account_number'] ?? '',
                'Designation' => $employee->workInformation?->jobPosition?->name ?? '',
                'Gender' => $employee->gender ?? '',
                'Address (Permanent)' => $info['permanent_address'] ?? $employee->address ?? '',
                'E-Mail' => $employee->email ?? '',
                'Aadhaar No.' => $info['aadhaar_number'] ?? '',
            ],
            'right' => [
                'Employee Code' => $employee->badge_id ?? '',
                'DOJ' => $employee->workInformation?->date_joining?->format('d/m/Y') ?? '',
                'Bank A/c No.' => $employee->bankDetail?->account_number ?? '',
                'ESI A/c No' => $info['esi_account_number'] ?? '',
                'Bank Name' => $employee->bankDetail?->bank_name ?? '',
                'Resignation Date' => $info['resignation_date'] ?? '',
                'DOB' => $employee->date_of_birth?->format('d/m/Y') ?? '',
                'UAN' => $info['uan_number'] ?? '',
                'Mobile' => $employee->phone ?? '',
            ],
        ];
    }

    private function attendance(
        Employee $employee,
        ?CarbonInterface $from,
        ?CarbonInterface $to,
        ?PayrollPayslip $payslip,
        PayrollSetting $settings,
    ): array {
        if (isset($employee->additional_info['payroll_attendance']) && is_array($employee->additional_info['payroll_attendance'])) {
            return $employee->additional_info['payroll_attendance'];
        }

        $calendarDays = ($from && $to)
            ? (float) (max(0, (int) abs($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()))) + 1)
            : (float) ($settings->default_working_days_per_month ?: 26);

        $workingDays = round(min($calendarDays, (float) ($settings->default_working_days_per_month ?: 26)), 2);
        $weeklyOff = max(0.0, round($calendarDays - $workingDays, 2));
        $paidHolidays = 0.0;

        $presentDays = 0.0;
        if ($settings->include_attendance_in_payroll && $from && $to) {
            $presentDays = (float) AttendanceRecord::query()
                ->where('employee_id', $employee->id)
                ->whereDate('attendance_date', '>=', $from->toDateString())
                ->whereDate('attendance_date', '<=', $to->toDateString())
                ->where(function ($query): void {
                    $query->whereNull('status')->orWhere('status', '!=', 'cancelled');
                })
                ->get(['attendance_date'])
                ->map(fn (AttendanceRecord $record): ?string => $record->attendance_date?->toDateString())
                ->filter()
                ->unique()
                ->count();
        }

        $paidLeaves = 0.0;
        $unpaidLeaves = 0.0;
        if ($settings->include_leave_in_payroll && $from && $to) {
            $periodStart = $from->copy()->startOfDay();
            $periodEnd = $to->copy()->startOfDay();

            $overlappingLeaves = LeaveRequest::query()
                ->with('leaveType')
                ->notWorkFromHome()
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereDate('from_date', '<=', $periodEnd->toDateString())
                ->whereDate('to_date', '>=', $periodStart->toDateString())
                ->get();

            foreach ($overlappingLeaves as $leaveRequest) {
                if (! $leaveRequest->from_date || ! $leaveRequest->to_date) {
                    continue;
                }

                $reqStart = $leaveRequest->from_date->copy()->startOfDay();
                $reqEnd = $leaveRequest->to_date->copy()->startOfDay();
                $overlapStart = $reqStart->gt($periodStart) ? $reqStart : $periodStart;
                $overlapEnd = $reqEnd->lt($periodEnd) ? $reqEnd : $periodEnd;

                if ($overlapEnd->lt($overlapStart)) {
                    continue;
                }

                $overlapDays = (float) ((int) abs($overlapStart->diffInDays($overlapEnd)) + 1);
                $durationDays = (float) $leaveRequest->duration_days;
                $clippedDays = $durationDays > 0 ? min($overlapDays, $durationDays) : $overlapDays;

                if ($leaveRequest->leaveType?->is_paid ?? true) {
                    $paidLeaves += $clippedDays;
                } else {
                    $unpaidLeaves += $clippedDays;
                }
            }
        }

        $debitDays = (float) $this->matchingPayrollDeductions($employee, $from, $to, $payslip)->sum('salary_debit_days');
        $lwp = round($unpaidLeaves + $debitDays, 2);
        $netPaidDays = max(0.0, round($calendarDays - $lwp, 2));

        $result = [
            'Total Paid Days' => round($calendarDays, 2),
            'Paid Holidays' => $paidHolidays,
            'LWP' => $lwp,
            'Present Days' => round($presentDays, 2),
            'Weekly-Off' => $weeklyOff,
            'Working Days' => $workingDays,
            'Net Paid Days' => $netPaidDays,
            'Paid Leaves' => round($paidLeaves, 2),
        ];

        if ($settings->include_timesheet_in_payroll && $from && $to) {
            $result['Timesheet Hours'] = round((float) Timesheet::desktopSynced()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['submitted', 'approved'])
                ->whereDate('date', '>=', $from->toDateString())
                ->whereDate('date', '<=', $to->toDateString())
                ->sum('hours_spent'), 2);
        }

        return $result;
    }

    private function leaveRows(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        $entitlement = $this->annualLeaveEntitlement($employee);
        $carriedForward = (float) ($employee->additional_info['payroll_carried_forward_leaves'] ?? 0);

        if (! $from || ! $to) {
            return [
                ['type' => 'PL', 'eligible' => $entitlement, 'carried_forward' => $carriedForward, 'availed' => 0, 'previous_used' => 0, 'total_availed' => 0, 'closing_balance' => $entitlement + $carriedForward],
            ];
        }

        [$fyStart, $fyEnd] = $this->financialYearBoundsForDate($from);

        $periodStart = $from->copy()->startOfDay();
        $periodEnd = $to->copy()->endOfDay();
        $effectivePeriodEnd = $periodEnd->gt($fyEnd) ? $fyEnd : $periodEnd;

        $approvedPaidLeaves = LeaveRequest::query()
            ->notWorkFromHome()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereHas('leaveType', fn ($query) => $query->where('is_paid', true));

        $previousUsedRequests = (clone $approvedPaidLeaves)
            ->whereDate('from_date', '>=', $fyStart->toDateString())
            ->whereDate('from_date', '<', $periodStart->toDateString())
            ->sum('duration_days');

        $availedRequests = (clone $approvedPaidLeaves)
            ->whereDate('from_date', '>=', $periodStart->toDateString())
            ->whereDate('from_date', '<=', $effectivePeriodEnd->toDateString())
            ->sum('duration_days');

        $leaveDeductions = LeaveDeduction::query()
            ->where('employee_id', $employee->id);

        $previousDeducted = (clone $leaveDeductions)
            ->whereDate('deduction_date', '>=', $fyStart->toDateString())
            ->whereDate('deduction_date', '<', $periodStart->toDateString())
            ->sum('days');

        $availedDeducted = (clone $leaveDeductions)
            ->whereDate('deduction_date', '>=', $periodStart->toDateString())
            ->whereDate('deduction_date', '<=', $effectivePeriodEnd->toDateString())
            ->sum('days');

        $previousUsed = round((float) $previousUsedRequests + (float) $previousDeducted, 2);
        $availed = round((float) $availedRequests + (float) $availedDeducted, 2);
        $totalAvailed = round($previousUsed + $availed, 2);

        return [
            [
                'type' => 'PL',
                'eligible' => $entitlement,
                'carried_forward' => $carriedForward,
                'availed' => $availed,
                'previous_used' => $previousUsed,
                'total_availed' => $totalAvailed,
                'closing_balance' => max(0, round($entitlement + $carriedForward - $totalAvailed, 2)),
            ],
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function financialYearBoundsForDate(CarbonInterface $date): array
    {
        $leaveBalance = $this->leaveBalance ?? app(LeaveBalanceService::class);

        if (method_exists($leaveBalance, 'financialYearForDate') && method_exists($leaveBalance, 'financialYearBounds')) {
            $fy = $leaveBalance->financialYearForDate($date);

            return $leaveBalance->financialYearBounds($fy);
        }

        $fy = $date->month >= 4 ? $date->year : $date->year - 1;

        return [
            Carbon::create($fy, 4, 1)->startOfDay(),
            Carbon::create($fy + 1, 3, 31)->endOfDay(),
        ];
    }

    private function annualLeaveEntitlement(Employee $employee): float
    {
        $leaveBalance = $this->leaveBalance ?? app(LeaveBalanceService::class);

        if (method_exists($leaveBalance, 'annualEntitlement')) {
            return $leaveBalance->annualEntitlement($employee);
        }

        $employeeEntitlement = $employee->additional_info['annual_leave_days'] ?? null;

        if ($employeeEntitlement !== null && $employeeEntitlement !== '') {
            return (float) $employeeEntitlement;
        }

        return (float) LeaveSetting::firstOrCreate([], [
            'annual_leave_days' => 12,
            'approval_required' => true,
        ])->annual_leave_days;
    }

    private function components(Employee $employee, string $key, array $defaults): array
    {
        $components = $employee->additional_info['payroll_'.$key] ?? $defaults;

        if (! is_array($components)) {
            return [];
        }

        return array_map(fn (array $row): array => [
            'name' => $row['name'] ?? $row[0] ?? '',
            'amount' => round((float) ($row['amount'] ?? $row[1] ?? 0), 2),
        ], $components);
    }

    private function salaryRuleComponents(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to, ?PayrollPayslip $payslip = null): array
    {
        $resolver = $this->salaryResolver ?? app(EmployeeSalaryResolver::class);
        $contract = $resolver->activeContract($employee, $from, $to);
        $basicSalary = $resolver->resolveBasicSalary($employee, $contract);

        $earnings = [];
        $deductions = [];
        $employerContributions = [];
        $configurationMissing = false;
        $hasExplicitComponents = isset($employee->additional_info['payroll_earnings'])
            || isset($employee->additional_info['payroll_deductions']);

        if ($hasExplicitComponents) {
            $earnings = $resolver->applyBasicSalaryToEarnings(
                $this->components($employee, 'earnings', []),
                $basicSalary,
            );
            $deductions = $this->components($employee, 'deductions', []);
            $employerContributions = $this->components($employee, 'employer_contributions', []);
        } else {
            $reference = $contract?->salary_structure ?: ($employee->additional_info['salary_structure_reference'] ?? null);
            $structure = $resolver->findStructure($reference);
            $rules = $resolver->effectiveRules($structure);

            if ($rules->isEmpty() && $basicSalary === null) {
                $configurationMissing = true;
            } else {
                $evaluated = $resolver->evaluateRules($rules, $basicSalary);
                $earnings = $evaluated['earnings'];
                $deductions = $evaluated['deductions'];
                $employerContributions = $evaluated['employer_contributions'];
            }
        }

        $reimbursements = $this->matchingReimbursements($employee, $from, $to);
        $reimbursementTotal = round((float) $reimbursements->sum('amount'), 2);
        if ($reimbursementTotal > 0) {
            $earnings[] = ['name' => 'REIMBURSEMENTS', 'amount' => $reimbursementTotal];
        }

        $payrollDebitTotal = round((float) $this->matchingPayrollDeductions($employee, $from, $to, $payslip)->sum('amount'), 2);
        if ($payrollDebitTotal > 0) {
            $deductions[] = ['name' => 'LEAVE EXHAUSTION / SALARY DEBIT', 'amount' => $payrollDebitTotal];
        }

        $loanInstallments = $this->matchingLoanInstallments($employee, $from, $to);
        $loanRecoveryTotal = round((float) $loanInstallments->sum('remaining_amount'), 2);
        if ($loanRecoveryTotal > 0) {
            $deductions[] = ['name' => 'LOAN RECOVERY', 'amount' => $loanRecoveryTotal];
        }

        $grossEarnings = $this->sum($earnings);
        if (isset($employerContributions[0]['name']) && strtoupper((string) $employerContributions[0]['name']) === 'GROSS EARNING') {
            $employerContributions[0]['amount'] = $grossEarnings;
        } else {
            array_unshift($employerContributions, ['name' => 'GROSS EARNING', 'amount' => $grossEarnings]);
        }

        return [
            'earnings' => $earnings,
            'deductions' => $deductions,
            'employer_contributions' => $employerContributions,
            'configuration_missing' => $configurationMissing,
            'integrated' => [
                'reimbursement_ids' => $reimbursements->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
                'loan_installment_ids' => $loanInstallments->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
                'loan_installments' => $loanInstallments->map(fn (EmployeeLoanInstallment $installment): array => [
                    'id' => (int) $installment->id,
                    'employee_loan_id' => (int) $installment->employee_loan_id,
                    'scheduled_amount' => round((float) $installment->remaining_amount, 2),
                ])->values()->all(),
            ],
        ];
    }

    private function matchingReimbursements(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to): Collection
    {
        if (! $from || ! $to) {
            return collect();
        }

        return PayrollReimbursement::query()
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereDate('expense_date', '>=', $from->toDateString())
            ->whereDate('expense_date', '<=', $to->toDateString())
            ->orderBy('expense_date')
            ->orderBy('id')
            ->get();
    }

    private function matchingLoanInstallments(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to): Collection
    {
        if (! $from || ! $to) {
            return collect();
        }

        $loanSetting = LoanSetting::query()->first();
        if (($loanSetting?->default_payment_method ?? 'salary_deduction') !== 'salary_deduction') {
            return collect();
        }

        return EmployeeLoanInstallment::query()
            ->whereIn('status', ['pending', 'partial'])
            ->where('remaining_amount', '>', 0)
            ->whereDate('payment_date', '>=', $from->toDateString())
            ->whereDate('payment_date', '<=', $to->toDateString())
            ->whereHas('loan', function ($query) use ($employee): void {
                $query->where('employee_id', $employee->id)
                    ->where('status', 'approved');
            })
            ->orderBy('payment_date')
            ->orderBy('id')
            ->get();
    }

    private function matchingPayrollDeductions(Employee $employee, ?CarbonInterface $from, ?CarbonInterface $to, ?PayrollPayslip $payslip = null): Collection
    {
        return PayrollDeduction::query()
            ->where('employee_id', $employee->id)
            ->whereNotIn('status', ['waived', 'cancelled'])
            ->where(function ($query) use ($payslip, $from, $to): void {
                if ($payslip && $payslip->exists) {
                    $query->where('payroll_payslip_id', $payslip->id)
                        ->orWhere(function ($unlinked) use ($from, $to): void {
                            $unlinked->whereNull('payroll_payslip_id')
                                ->where('status', 'pending');

                            if ($from && $to) {
                                $unlinked
                                    ->whereDate('deduction_date', '>=', $from->toDateString())
                                    ->whereDate('deduction_date', '<=', $to->toDateString());
                            }
                        });
                } else {
                    $query->whereNull('payroll_payslip_id')
                        ->where('status', 'pending');

                    if ($from && $to) {
                        $query
                            ->whereDate('deduction_date', '>=', $from->toDateString())
                            ->whereDate('deduction_date', '<=', $to->toDateString());
                    }
                }
            })
            ->get();
    }

    private function rollingPaidSummary(PayrollPayslip $payslip, array $currentEarnings, array $currentDeductions, ?CarbonInterface $from, ?CarbonInterface $to): array
    {
        $periodEnd = $to ?? now();
        $windowStart = $periodEnd->copy()->startOfMonth()->subMonths(11);
        $periodStart = $from ?? $periodEnd->copy()->startOfMonth();
        $earningTotals = [];
        $deductionTotals = [];

        $previousPayslips = PayrollPayslip::query()
            ->where('employee_id', $payslip->employee_id)
            ->when($payslip->exists, fn ($query) => $query->where('id', '!=', $payslip->id))
            ->whereNotNull('calculation_snapshot')
            ->whereDate('date_to', '>=', $windowStart->toDateString())
            ->whereDate('date_to', '<', $periodEnd->toDateString())
            ->orderBy('date_from')
            ->get();

        foreach ($previousPayslips as $previousPayslip) {
            $snapshot = $previousPayslip->calculation_snapshot ?? [];
            $this->addRowsToTotals($earningTotals, $snapshot['earnings'] ?? []);
            $this->addRowsToTotals($deductionTotals, $snapshot['deductions'] ?? []);

            if ($previousPayslip->date_from && $previousPayslip->date_from->lt($periodStart)) {
                $periodStart = $previousPayslip->date_from;
            }
        }

        $this->addRowsToTotals($earningTotals, $currentEarnings);
        $this->addRowsToTotals($deductionTotals, $currentDeductions);

        $gross = $this->sum($earningTotals);
        $deductionTotal = $this->sum($deductionTotals);
        $netPay = round($gross - $deductionTotal, 2);

        return [
            'heading' => 'Salary Paid From '.$periodStart->format('M/Y').' To '.$periodEnd->format('M/Y'),
            'earnings' => array_values($earningTotals),
            'deductions' => array_values($deductionTotals),
            'totals' => [
                'gross_earnings' => $gross,
                'gross_deductions' => $deductionTotal,
                'net_pay' => $netPay,
                'net_pay_words' => $this->words->convert($netPay),
            ],
        ];
    }

    private function addRowsToTotals(array &$totals, array $rows): void
    {
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            if (! $name) {
                continue;
            }

            if (! isset($totals[$name])) {
                $totals[$name] = ['name' => $name, 'amount' => 0.0];
            }

            $totals[$name]['amount'] = round($totals[$name]['amount'] + (float) ($row['amount'] ?? 0), 2);
        }
    }

    private function payrollSettings(): PayrollSetting
    {
        return PayrollSetting::firstOrCreate([], [
            'default_currency_code' => 'INR',
            'payroll_approval_required' => true,
            'include_attendance_in_payroll' => true,
            'include_leave_in_payroll' => true,
            'include_timesheet_in_payroll' => false,
            'default_working_days_per_month' => 26,
            'default_working_hours_per_day' => 8,
        ]);
    }

    private function currencySymbol(string $code): string
    {
        return match (strtoupper(trim($code))) {
            'INR' => 'Rs.',
            'USD' => '$',
            'EUR' => 'EUR',
            'GBP' => 'GBP',
            'AED' => 'AED',
            'SGD' => 'S$',
            'AUD' => 'A$',
            'CAD' => 'C$',
            'JPY' => 'JPY',
            default => strtoupper(trim($code)) ?: 'Rs.',
        };
    }

    private function normalizeComponentRows(array $rows): array
    {
        $normalized = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            $rawAmount = $row['amount'] ?? null;

            if ($name === '' && ($rawAmount === null || $rawAmount === '')) {
                continue;
            }

            $normalized[] = [
                'name' => $name,
                'amount' => round((float) ($rawAmount ?? 0), 2),
            ];
        }

        return $normalized;
    }

    private function normalizeLeaveRows(array $rows): array
    {
        $normalized = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $type = trim((string) ($row['type'] ?? ''));
            $numericKeys = ['eligible', 'carried_forward', 'availed', 'previous_used', 'total_availed', 'closing_balance'];
            $allEmpty = $type === '';

            foreach ($numericKeys as $key) {
                $val = $row[$key] ?? null;
                if ($val !== null && $val !== '') {
                    $allEmpty = false;
                    break;
                }
            }

            if ($allEmpty) {
                continue;
            }

            $normalized[] = [
                'type' => $type,
                'eligible' => round((float) ($row['eligible'] ?? 0), 2),
                'carried_forward' => round((float) ($row['carried_forward'] ?? 0), 2),
                'availed' => round((float) ($row['availed'] ?? 0), 2),
                'previous_used' => round((float) ($row['previous_used'] ?? 0), 2),
                'total_availed' => round((float) ($row['total_availed'] ?? 0), 2),
                'closing_balance' => round((float) ($row['closing_balance'] ?? 0), 2),
            ];
        }

        return $normalized;
    }

    private function normalizeMiscellaneousRows(array $rows): array
    {
        $normalized = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $label = trim((string) ($row['label'] ?? ''));
            $rawAmount = $row['amount'] ?? null;

            if ($label === '' && ($rawAmount === null || $rawAmount === '')) {
                continue;
            }

            $normalized[] = [
                'label' => $label,
                'amount' => round((float) ($rawAmount ?? 0), 2),
            ];
        }

        return $normalized;
    }

    private function resolveManualNumericTotal(
        array $input,
        string $groupKey,
        string $fieldKey,
        float $computed,
        string $manualKey = 'totals_manual',
        string $baselineKey = 'totals_baseline',
    ): float {
        $group = is_array($input[$groupKey] ?? null) ? $input[$groupKey] : [];
        if (! array_key_exists($fieldKey, $group) || $group[$fieldKey] === null || $group[$fieldKey] === '') {
            return round($computed, 2);
        }

        $manualFlags = is_array($input[$manualKey] ?? null) ? $input[$manualKey] : [];
        if (filter_var($manualFlags[$fieldKey] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return round((float) $group[$fieldKey], 2);
        }

        if (! array_key_exists($baselineKey, $input) || ! is_array($input[$baselineKey])) {
            return round((float) $group[$fieldKey], 2);
        }

        $baseline = $input[$baselineKey][$fieldKey] ?? null;
        if ($baseline === null || round((float) $group[$fieldKey], 2) !== round((float) $baseline, 2)) {
            return round((float) $group[$fieldKey], 2);
        }

        return round($computed, 2);
    }

    private function resolveManualTextTotal(
        array $input,
        string $groupKey,
        string $fieldKey,
        string $computed,
        string $manualKey = 'totals_manual',
        string $baselineKey = 'totals_baseline',
    ): string {
        $group = is_array($input[$groupKey] ?? null) ? $input[$groupKey] : [];
        if (! array_key_exists($fieldKey, $group)) {
            return $computed;
        }

        $value = trim((string) ($group[$fieldKey] ?? ''));
        if ($value === '') {
            return $computed;
        }

        $manualFlags = is_array($input[$manualKey] ?? null) ? $input[$manualKey] : [];
        if (filter_var($manualFlags[$fieldKey] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return $value;
        }

        if (! array_key_exists($baselineKey, $input) || ! is_array($input[$baselineKey])) {
            return $value;
        }

        $baseline = trim((string) ($input[$baselineKey][$fieldKey] ?? ''));
        if ($value !== $baseline) {
            return $value;
        }

        return $computed;
    }

    private function sum(array $rows): float
    {
        return round(array_sum(array_column($rows, 'amount')), 2);
    }
}
