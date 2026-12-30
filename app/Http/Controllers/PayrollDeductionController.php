<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\PayrollDeduction;
use App\Models\PayrollPayslip;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\LeaveBalanceService;
use App\Services\Payroll\PayslipSnapshotService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PayrollDeductionController extends Controller
{
    public function __construct(private readonly LeaveBalanceService $leaveBalance) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        $isPayrollAdmin = $this->isPayrollAdmin($user);
        $canManageDeductions = $this->canManageDeductions($user);

        if (! $isPayrollAdmin && ! $user?->employee) {
            abort(403, 'Employee profile is required to view payroll deductions.');
        }

        $status = $request->string('status')->toString();
        $billingMonth = $request->string('billing_month')->toString();
        $employeeId = $request->integer('employee_id');

        $query = PayrollDeduction::with('employee.workInformation.department', 'payslip', 'createdBy')
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($billingMonth !== '', fn ($q) => $q->where('billing_month', $billingMonth));

        if ($isPayrollAdmin) {
            if ($employeeId > 0) {
                $query->where('employee_id', $employeeId);
            }
        } else {
            $query->where('employee_id', $user->employee->id);
        }

        $summaryQuery = clone $query;
        $deductions = $query->orderByDesc('deduction_date')->orderByDesc('id')->paginate(20)->withQueryString();

        $allForSummary = $summaryQuery->get();

        return view('payroll.deductions-index', [
            'deductions' => $deductions,
            'status' => $status,
            'billingMonth' => $billingMonth,
            'employeeId' => $employeeId,
            'isPayrollAdmin' => $isPayrollAdmin,
            'canManageDeductions' => $canManageDeductions,
            'employees' => $isPayrollAdmin ? Employee::orderBy('first_name')->get() : collect(),
            'summary' => [
                'pending_amount' => (float) $allForSummary->where('status', 'pending')->sum('amount'),
                'applied_amount' => (float) $allForSummary->where('status', 'applied')->sum('amount'),
                'waived_amount' => (float) $allForSummary->where('status', 'waived')->sum('amount'),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $this->canManageDeductions($user)) {
            abort(403, 'You do not have permission to record payroll deductions.');
        }

        $data = $request->validate([
            'employee_id' => ['required', 'exists:employees,id'],
            'deduction_date' => ['required', 'date'],
            'salary_debit_days' => ['required', 'numeric', 'min:0.01', 'max:31'],
            'source_type' => ['required', 'in:leave_exhaustion,wfh_excess,late_arrival,manual'],
            'reason' => ['required', 'string', 'max:1000'],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'leave_deduction_days' => ['nullable', 'numeric', 'min:0', 'max:31'],
        ]);

        $employee = Employee::with('workInformation')->findOrFail($data['employee_id']);
        $rate = $this->leaveBalance->dailySalaryRate($employee);

        $salaryDebitDays = round((float) $data['salary_debit_days'], 2);
        $dailyRate = (float) $rate['daily_rate'];
        $amount = isset($data['amount']) && $data['amount'] !== null && $data['amount'] !== ''
            ? round((float) $data['amount'], 2)
            : round($salaryDebitDays * $dailyRate, 2);

        $date = Carbon::parse($data['deduction_date']);

        $deduction = PayrollDeduction::create([
            'employee_id' => $employee->id,
            'company_id' => $employee->workInformation?->company_id,
            'deduction_date' => $date->toDateString(),
            'billing_month' => $date->format('Y-m'),
            'source_type' => $data['source_type'],
            'leave_deduction_days' => round((float) ($data['leave_deduction_days'] ?? 0), 2),
            'salary_debit_days' => $salaryDebitDays,
            'daily_rate' => $dailyRate,
            'amount' => $amount,
            'currency_code' => $rate['currency_code'],
            'status' => 'pending',
            'reason' => $data['reason'],
            'created_by' => $user->id,
        ]);

        app(AuditLogger::class)->log(
            'payroll.deduction.created',
            $deduction,
            null,
            $deduction->toArray(),
            $request,
        );

        return redirect()->route('payroll.deductions.index')->with('status', 'Payroll deduction recorded.');
    }

    public function waive(Request $request, PayrollDeduction $deduction): RedirectResponse
    {
        if (! $this->canManageDeductions($request->user())) {
            abort(403, 'You do not have permission to waive payroll deductions.');
        }

        $rejectedStatus = DB::transaction(function () use ($request, $deduction): ?string {
            $locked = PayrollDeduction::query()
                ->lockForUpdate()
                ->findOrFail($deduction->id);

            if ($locked->status !== 'pending') {
                return (string) $locked->status;
            }

            $locked->update(['status' => 'waived']);

            app(AuditLogger::class)->log(
                'payroll.deduction.waived',
                $locked,
                ['status' => 'pending'],
                ['status' => 'waived'],
                $request,
            );

            return null;
        });

        if ($rejectedStatus !== null) {
            $message = $rejectedStatus === 'applied'
                ? 'Applied deductions cannot be waived.'
                : 'Only pending deductions can be waived.';

            return back()->withErrors(['status' => $message]);
        }

        return back()->with('status', 'Payroll deduction waived.');
    }

    public function destroy(Request $request, PayrollDeduction $deduction): RedirectResponse
    {
        if (! $this->canManageDeductions($request->user())) {
            abort(403, 'You do not have permission to delete payroll deductions.');
        }

        $error = DB::transaction(function () use ($request, $deduction): ?string {
            $locked = PayrollDeduction::query()
                ->lockForUpdate()
                ->findOrFail($deduction->id);

            $linkedPayslip = $locked->payroll_payslip_id
                ? PayrollPayslip::query()->lockForUpdate()->find($locked->payroll_payslip_id)
                : null;

            if ($locked->status === 'applied' || ($linkedPayslip !== null && in_array($linkedPayslip->status, ['approved', 'done'], true))) {
                return 'Applied deductions cannot be deleted.';
            }

            if ($linkedPayslip !== null && ! empty($linkedPayslip->calculation_snapshot['meta']['manual_override'])) {
                return 'Deductions linked to a manually edited payslip cannot be deleted until that payslip is recomputed or deleted.';
            }

            $oldValues = $locked->toArray();
            $locked->delete();

            if ($linkedPayslip !== null && ($linkedPayslip->status === 'computed' || $linkedPayslip->calculation_snapshot !== null)) {
                app(PayslipSnapshotService::class)->persist($linkedPayslip);
            }

            app(AuditLogger::class)->log(
                'payroll.deduction.deleted',
                $locked,
                $oldValues,
                null,
                $request,
            );

            return null;
        });

        if ($error !== null) {
            return back()->withErrors(['status' => $error]);
        }

        return redirect()->route('payroll.deductions.index')->with('status', 'Payroll deduction deleted.');
    }

    private function isPayrollAdmin(?User $user): bool
    {
        return $user !== null && $user->isSuperAdmin();
    }

    private function canManageDeductions(?User $user): bool
    {
        return $user !== null && $user->isSuperAdmin();
    }
}
