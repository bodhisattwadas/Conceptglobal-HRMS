# Laravel HRMS Salary Module - Payslip Implementation Specification

## 1. Objective

Add a complete Salary and Payroll module to the existing Laravel and MySQL HRMS system.

The module must:

- Store employee salary structures.
- Calculate monthly salary from attendance, leave, earnings, deductions, and employer contributions.
- Generate one payslip for every employee.
- Match the supplied payslip in section order, table structure, labels, totals, and print style.
- Show monthly values and financial-year-to-date values.
- Generate an A4 PDF that can be downloaded, printed, or emailed.
- Keep every processed payroll record unchanged after final approval.

---

## 2. Source Payslip Summary

The supplied sample is a one-page A4 payslip for February 2026.

### Company header

- Company logo at the top centre.
- Company name: `EYO SOLUTIONS INDIA LLP`
- Company address below the company name.
- Payslip title: `Pay Slip For the Month of Feb-2026`
- Salary period: `From 01/02/2026 To 28/02/2026`

### Main sections shown in the sample

1. Company header and salary period
2. Employee personal, employment, statutory, and bank details
3. Monthly attendance and payable-day summary
4. Leave balance table
5. Monthly earnings and deductions
6. Monthly net pay and amount in words
7. Employer contribution and total CTC
8. Miscellaneous salary summary
9. Financial-year-to-date salary summary
10. Computer-generated payslip notice

---

## 3. Exact Payslip Layout

The PDF must use the following order.

### 3.1 Header

Centre aligned:

```text
[COMPANY LOGO]
COMPANY NAME
COMPANY ADDRESS
Pay Slip For the Month of MMM-YYYY
(From DD/MM/YYYY To DD/MM/YYYY)
```

### 3.2 Employee details block

Use a bordered two-column block. Each side contains a label and value.

#### Left side

- Employee Name
- Father's Name
- PAN
- PF A/c No
- Designation
- Gender
- Address (Permanent)
- E-Mail
- Aadhaar No.

#### Right side

- Employee Code
- DOJ
- Bank A/c No.
- ESI A/c No
- Bank Name
- Resignation Date
- DOB
- UAN
- Mobile

Blank information must remain blank. Do not hide the row unless an administrator changes the payslip template.

### 3.3 Attendance summary block

Display the following values in two columns.

#### Left side

- Total Paid Days
- Paid Holidays
- LWP
- Present Days

#### Right side

- Weekly-Off
- Working Days
- Net Paid Days
- Paid Leaves

### 3.4 Leave summary table

Columns:

| Column | Meaning |
|---|---|
| Leave Type | PL, CL, SL, or another configured leave type |
| No. of Leaves Eligible | Leave allotted for the relevant period |
| Carried Forward From Previous Year | Brought-forward balance |
| No. of Leaves Availed | Leave used in the salary month |
| Previous Used | Leave used before the salary month |
| Total Availed | Current month availed + previous used |
| Closing Balance | Eligible + carried forward - total availed |

The final row must show totals for all leave types.

Sample PL calculation:

```text
Eligible: 24
Carried forward: 0
Current month availed: 1
Previous used: 5
Total availed: 6
Closing balance: 18
```

### 3.5 Monthly earnings and deductions table

The table has four columns:

| Earnings | Amount Rs. | Deductions | Amount Rs. |
|---|---:|---|---:|

Sample earning components:

- BASIC SALARY
- HRA
- LTA
- CHILDREN EDUCATION ALLOWANCE
- OTHERS

Sample deduction components:

- PF
- PROFESSION TAX

The last row must display:

- Total Earnings
- Total Deductions

Below the table:

```text
Net Pay : Rs. [amount]
In Words : Rs. [amount in words] Only
```

### 3.6 Employer contribution section

Heading:

```text
Employer's Contribution (CTC)
```

Sample rows:

- GROSS EARNING
- EMPLOYER'S PROVIDENT FUND
- EMPLOYER'S STATE INSURANCE
- Total

Below this section:

```text
Total CTC : Rs. [amount]
In Words : Rs. [amount in words] Only
```

### 3.7 Miscellaneous information section

Heading:

```text
Miscellaneous Information
```

Sample rows:

- MONTHLY CTC
- NET PAY OUT

### 3.8 Financial-year-to-date section

Heading format:

```text
Salary Paid From Apr/YYYY To MMM/YYYY
```

Use the same four-column earnings and deductions layout.

Sample earnings:

- BASIC SALARY
- HRA
- LTA
- CHILDREN EDUCATION ALLOWANCE
- TAXABLE INCENTIVE
- OTHERS

Sample deductions:

- PF
- PROFESSION TAX

The final rows must display:

- Gross Earnings
- Gross Deductions
- Net Pay
- Net pay in words

### 3.9 Footer

```text
This is a computer generated payslip, does not require signature.
```

---

## 4. Sample Values and Calculation Check

The sample February 2026 payslip contains the following monthly values.

### Earnings

| Component | Amount |
|---|---:|
| Basic Salary | 13,750.00 |
| HRA | 6,875.00 |
| LTA | 1,375.00 |
| Children Education Allowance | 200.00 |
| Others | 3,500.00 |
| **Total Earnings** | **25,700.00** |

### Deductions

| Component | Amount |
|---|---:|
| PF | 1,800.00 |
| Profession Tax | 150.00 |
| **Total Deductions** | **1,950.00** |

### Net pay

```text
Net Pay = Total Earnings - Total Deductions
Net Pay = 25,700.00 - 1,950.00
Net Pay = 23,750.00
```

### Employer contribution and CTC

| Component | Amount |
|---|---:|
| Gross Earning | 25,700.00 |
| Employer's Provident Fund | 1,800.00 |
| Employer's State Insurance | Nil |
| **Total CTC** | **27,500.00** |

```text
Total CTC = Gross Earning + Employer Contributions
Total CTC = 25,700.00 + 1,800.00 + 0.00
Total CTC = 27,500.00
```

### Financial-year-to-date check

The sample covers April 2025 to February 2026, which is 11 months.

| Component | Calculation | Total |
|---|---:|---:|
| Basic Salary | 13,750 x 11 | 151,250.00 |
| HRA | 6,875 x 11 | 75,625.00 |
| LTA | 1,375 x 11 | 15,125.00 |
| Children Education Allowance | 200 x 11 | 2,200.00 |
| Taxable Incentive | Stored transaction | 5,000.00 |
| Others | 3,500 x 11 | 38,500.00 |
| **Gross Earnings** | Sum of all earnings | **287,700.00** |
| PF | 1,800 x 11 | 19,800.00 |
| Profession Tax | 150 x 11 | 1,650.00 |
| **Gross Deductions** | Sum of all deductions | **21,450.00** |
| **Net Pay** | 287,700 - 21,450 | **266,250.00** |

The salary module must calculate this section from finalised payroll records. It must not multiply the current month's salary blindly because salary components may change during the year.

---

## 5. Required Employee Data

The existing employee record must contain, or be linked to, the following fields.

| Field | Suggested database column |
|---|---|
| Employee name | `name` |
| Father's name | `father_name` |
| Employee code | `employee_code` |
| PAN | `pan_number` |
| PF account number | `pf_account_number` |
| UAN | `uan_number` |
| ESI account number | `esi_account_number` |
| Aadhaar number | `aadhaar_number` |
| Gender | `gender` |
| Date of birth | `date_of_birth` |
| Date of joining | `date_of_joining` |
| Resignation date | `resignation_date` |
| Designation | `designation_id` or `designation` |
| Permanent address | `permanent_address` |
| Email | `email` |
| Mobile | `mobile` |
| Bank name | `bank_name` |
| Bank account number | `bank_account_number` |
| Bank branch | `bank_branch` |
| IFSC | `bank_ifsc` |

Sensitive values such as Aadhaar and bank account numbers should be encrypted at rest or protected through restricted access.

---

## 6. Salary Component Design

Do not hard-code Basic, HRA, PF, or Profession Tax directly in the payslip template. Create configurable salary components.

### Component types

- Earning
- Employee deduction
- Employer contribution
- Information-only component

### Suggested component fields

```text
id
name
code
component_type
calculation_type
fixed_amount
percentage
percentage_of_component_id
is_taxable
is_pf_applicable
is_esi_applicable
is_recurring
show_on_payslip
show_in_ytd
show_in_ctc
display_order
active
created_at
updated_at
```

### Calculation types

- Fixed amount
- Percentage of another component
- Formula-based
- Attendance-prorated
- Manual amount

### Recommended initial components

| Code | Name | Type | Sample calculation |
|---|---|---|---|
| BASIC | Basic Salary | Earning | Fixed or attendance-prorated |
| HRA | HRA | Earning | 50% of Basic in the sample |
| LTA | LTA | Earning | 10% of Basic in the sample |
| CEA | Children Education Allowance | Earning | Fixed |
| OTHER | Others | Earning | Fixed/manual |
| TAX_INC | Taxable Incentive | Earning | Manual or transaction-based |
| PF_EMP | PF | Employee deduction | Rule-based or fixed |
| PT | Profession Tax | Employee deduction | State slab or fixed |
| PF_ER | Employer's Provident Fund | Employer contribution | Rule-based or fixed |
| ESI_ER | Employer's State Insurance | Employer contribution | Rule-based |

The sample alone does not prove that HRA, LTA, PF, or Profession Tax always follow these sample relationships. The rules must remain configurable.

---

## 7. Suggested Database Tables

Use migrations that match the naming style of the existing HRMS.

### 7.1 `salary_components`

Stores all earning, deduction, and employer-contribution definitions.

Important fields:

```text
id
name
code
component_type
calculation_type
percentage
fixed_amount
base_component_id
is_recurring
is_taxable
show_on_payslip
show_in_ytd
show_in_ctc
display_order
active
timestamps
```

### 7.2 `salary_structures`

Defines a named salary structure.

```text
id
name
description
effective_from
effective_to
active
timestamps
```

### 7.3 `salary_structure_components`

Connects components to a salary structure.

```text
id
salary_structure_id
salary_component_id
calculation_type
amount
percentage
base_component_id
formula
minimum_amount
maximum_amount
display_order
timestamps
```

### 7.4 `employee_salary_assignments`

Stores the salary structure assigned to an employee.

```text
id
employee_id
salary_structure_id
effective_from
effective_to
monthly_ctc
monthly_gross
notes
created_by
approved_by
approved_at
timestamps
```

Do not overwrite an old assignment when salary changes. Close the old assignment and create a new effective-dated assignment.

### 7.5 `employee_salary_overrides`

Stores employee-specific component changes.

```text
id
employee_salary_assignment_id
salary_component_id
amount
percentage
formula
effective_from
effective_to
timestamps
```

### 7.6 `payroll_runs`

One record for each company payroll period.

```text
id
company_id
payroll_year
payroll_month
period_start
period_end
status
processed_at
processed_by
approved_at
approved_by
locked_at
notes
timestamps
```

Recommended statuses:

```text
draft
calculated
under_review
approved
locked
cancelled
```

### 7.7 `payroll_entries`

One payroll result for one employee in one payroll run.

```text
id
payroll_run_id
employee_id
employee_salary_assignment_id
calendar_days
working_days
weekly_off_days
paid_holidays
present_days
paid_leave_days
lwp_days
net_paid_days
total_paid_days
gross_earnings
total_deductions
net_pay
employer_contribution
total_ctc
currency
calculation_snapshot
status
timestamps
```

`calculation_snapshot` should contain a JSON copy of the employee, attendance, salary-rule, and component data used during calculation. This protects old payslips when master data changes later.

### 7.8 `payroll_entry_components`

Stores every calculated component.

```text
id
payroll_entry_id
salary_component_id
component_name
component_code
component_type
amount
is_manual
formula_snapshot
display_order
timestamps
```

Store the component name and code as a snapshot. Do not depend only on the master component table for old payslips.

### 7.9 `payroll_attendance_summaries`

Optional table when attendance is not already available in a suitable format.

```text
id
payroll_run_id
employee_id
calendar_days
working_days
weekly_off_days
paid_holidays
present_days
paid_leave_days
lwp_days
net_paid_days
total_paid_days
source
verified_by
verified_at
timestamps
```

### 7.10 `employee_leave_ledger`

Use the existing leave module if present. Otherwise, keep a transaction ledger rather than only one balance field.

```text
id
employee_id
leave_type_id
transaction_date
transaction_type
credit
debit
reference_type
reference_id
remarks
timestamps
```

### 7.11 `payslip_documents`

Stores generated PDF records.

```text
id
payroll_entry_id
file_path
file_name
file_hash
generated_by
generated_at
emailed_at
timestamps
```

---

## 8. Payroll Calculation Rules

### 8.1 Payable days

The sample contains:

```text
Calendar days / Total paid days: 28
Working days: 24
Weekly-off: 4
Present days: 27
Paid leave: 1
LWP: 0
Net paid days: 28
Paid holidays: 4
```

The relationship between `Paid Holidays: 4`, `Weekly-Off: 4`, and `Working Days: 24` is not fully clear from the sample. Do not force a formula based only on this payslip.

Recommended configurable formulas:

```text
Net Paid Days = Present Days + Paid Leave Days + Eligible Paid Holidays + Eligible Weekly-Off Days
LWP Days = Unpaid approved leave + unauthorised absence
Payable Ratio = Net Paid Days / Salary Basis Days
```

The company must choose the salary basis:

- Calendar days
- Fixed 30 days
- Actual working days
- Custom company rule

### 8.2 Earnings

For each earning component:

```text
If fixed and not prorated:
    Payable Amount = Configured Amount

If attendance-prorated:
    Payable Amount = Configured Amount x Payable Ratio

If percentage-based:
    Payable Amount = Base Component Amount x Percentage / 100

If manual:
    Payable Amount = Approved Manual Amount
```

### 8.3 Employee deductions

```text
Total Deductions = Sum of all employee deduction components
```

Deductions may include:

- PF
- ESI
- Profession Tax
- TDS
- Loan recovery
- Salary advance recovery
- Other deduction

### 8.4 Net pay

```text
Net Pay = Gross Earnings - Total Deductions
```

### 8.5 Employer contribution

```text
Employer Contribution = Employer PF + Employer ESI + Other Employer Contributions
Total CTC = Gross Earnings + Employer Contribution
```

### 8.6 Financial-year-to-date values

For Indian payroll, the sample uses April to March financial-year logic.

```text
Financial Year Start = 1 April
Financial Year End = 31 March
```

For a February 2026 payslip:

```text
YTD Period = April 2025 to February 2026
```

YTD values must be calculated by summing finalised or locked payroll component records for the employee from the financial-year start through the current payroll month.

Do not include cancelled payroll entries.

### 8.7 Rounding

Store amounts with at least two decimal places.

Recommended database type:

```text
DECIMAL(15,2)
```

Recommended processing order:

1. Calculate component amount with higher internal precision.
2. Round each final payslip component to two decimals.
3. Calculate totals from the rounded component amounts.
4. Store final amounts.

### 8.8 Amount in words

Create a reusable service that converts an amount into Indian numbering words.

Examples:

```text
23,750.00 -> Twenty Three Thousand Seven Hundred Fifty Only
27,500.00 -> Twenty Seven Thousand Five Hundred Only
266,250.00 -> Two Lakh Sixty Six Thousand Two Hundred Fifty Only
```

The output must use `Lakh` and `Crore`, not only the international million format.

---

## 9. Payroll Processing Workflow

### Step 1: Configure company payroll profile

Store:

- Company name
- Address
- Logo
- PF registration details
- ESI registration details
- Financial-year start month
- Salary calculation basis
- Payslip footer text

### Step 2: Create salary components

The administrator creates earnings, deductions, and employer contributions.

### Step 3: Create salary structures

The administrator creates reusable salary structures and component rules.

### Step 4: Assign salary structure to employee

The system stores an effective date and any employee-specific overrides.

### Step 5: Prepare attendance and leave summary

The system loads attendance, weekly off, holiday, paid leave, and LWP values for the selected month.

### Step 6: Create payroll run

The administrator selects:

- Month
- Year
- Payroll period
- Department, branch, or all employees

### Step 7: Calculate payroll

The system creates one payroll entry for each eligible employee.

### Step 8: Review exceptions

Show warnings for:

- Missing salary structure
- Missing bank details
- Missing PAN, PF, UAN, or ESI data
- Negative net pay
- Attendance not approved
- Manual salary changes
- Duplicate payroll entry
- Salary assignment not effective for the period

### Step 9: Approve and lock payroll

After approval:

- Prevent normal editing.
- Permit correction only through an authorised reversal or adjustment process.
- Keep an audit trail.

### Step 10: Generate payslips

Allow:

- Individual PDF download
- Bulk ZIP download
- Employee portal access
- Email delivery
- Regeneration from stored payroll snapshots

---

## 10. Required Screens

### 10.1 Salary dashboard

Show:

- Current payroll month
- Number of employees
- Gross payroll
- Total deductions
- Net payroll
- Employer contributions
- Total CTC
- Draft, approved, and locked run counts

### 10.2 Salary component management

Functions:

- Add component
- Edit component
- Set component type
- Set formula or percentage
- Set payslip display order
- Activate or deactivate component

### 10.3 Salary structure management

Functions:

- Create structure
- Add components
- Set amounts or formulas
- Preview monthly gross and CTC
- Duplicate an existing structure

### 10.4 Employee salary assignment

Functions:

- Assign salary structure
- Set effective date
- Add component overrides
- View salary revision history
- Show calculated monthly salary

### 10.5 Payroll run screen

Functions:

- Select month and period
- Load employees
- Calculate payroll
- Recalculate selected employees
- Add approved one-time earning or deduction
- Show validation warnings
- Submit for approval
- Lock payroll

### 10.6 Payroll employee detail screen

Tabs or sections:

- Employee data
- Attendance summary
- Leave summary
- Earnings
- Deductions
- Employer contributions
- YTD totals
- Calculation log
- Payslip preview

### 10.7 Payslip list

Filters:

- Month
- Year
- Employee
- Employee code
- Department
- Branch
- Status

Actions:

- View
- Download PDF
- Email
- Bulk download
- Regenerate

---

## 11. Suggested Laravel Structure

```text
app/
  Models/
    SalaryComponent.php
    SalaryStructure.php
    SalaryStructureComponent.php
    EmployeeSalaryAssignment.php
    EmployeeSalaryOverride.php
    PayrollRun.php
    PayrollEntry.php
    PayrollEntryComponent.php
    PayrollAttendanceSummary.php
    PayslipDocument.php

  Services/
    Payroll/
      PayrollCalculator.php
      AttendanceSummaryService.php
      LeaveSummaryService.php
      SalaryComponentResolver.php
      PayrollValidationService.php
      PayrollYtdService.php
      AmountInWordsService.php
      PayslipPdfService.php
      PayrollLockService.php

  Http/Controllers/
    SalaryComponentController.php
    SalaryStructureController.php
    EmployeeSalaryController.php
    PayrollRunController.php
    PayrollEntryController.php
    PayslipController.php

  Http/Requests/
    StoreSalaryComponentRequest.php
    StoreSalaryStructureRequest.php
    AssignEmployeeSalaryRequest.php
    CreatePayrollRunRequest.php
    UpdatePayrollEntryRequest.php

  Policies/
    PayrollRunPolicy.php
    PayrollEntryPolicy.php
    PayslipPolicy.php

resources/views/payroll/
  dashboard.blade.php
  components/
  structures/
  employee-salary/
  runs/
  entries/
  payslips/
    show.blade.php
    pdf.blade.php
```

---

## 12. Suggested Routes

```php
Route::middleware(['auth'])->prefix('payroll')->name('payroll.')->group(function () {
    Route::resource('components', SalaryComponentController::class);
    Route::resource('structures', SalaryStructureController::class);

    Route::get('employees/{employee}/salary', [EmployeeSalaryController::class, 'show'])
        ->name('employees.salary.show');
    Route::post('employees/{employee}/salary', [EmployeeSalaryController::class, 'store'])
        ->name('employees.salary.store');

    Route::resource('runs', PayrollRunController::class);
    Route::post('runs/{run}/calculate', [PayrollRunController::class, 'calculate'])
        ->name('runs.calculate');
    Route::post('runs/{run}/submit', [PayrollRunController::class, 'submit'])
        ->name('runs.submit');
    Route::post('runs/{run}/approve', [PayrollRunController::class, 'approve'])
        ->name('runs.approve');
    Route::post('runs/{run}/lock', [PayrollRunController::class, 'lock'])
        ->name('runs.lock');

    Route::get('entries/{entry}', [PayrollEntryController::class, 'show'])
        ->name('entries.show');
    Route::put('entries/{entry}', [PayrollEntryController::class, 'update'])
        ->name('entries.update');
    Route::post('entries/{entry}/recalculate', [PayrollEntryController::class, 'recalculate'])
        ->name('entries.recalculate');

    Route::get('payslips/{entry}/preview', [PayslipController::class, 'preview'])
        ->name('payslips.preview');
    Route::get('payslips/{entry}/download', [PayslipController::class, 'download'])
        ->name('payslips.download');
    Route::post('payslips/{entry}/email', [PayslipController::class, 'email'])
        ->name('payslips.email');
});
```

Use the project's existing permission package or role system.

---

## 13. Payroll Calculator Design

Use one central service for all calculations. Do not calculate salary separately in controllers, Blade files, or PDF views.

### Suggested flow

```php
public function calculate(Employee $employee, PayrollRun $run): PayrollEntry
{
    $assignment = $this->salaryAssignmentResolver
        ->forEmployeeAndDate($employee, $run->period_end);

    $attendance = $this->attendanceSummaryService
        ->forEmployeeAndPeriod($employee, $run->period_start, $run->period_end);

    $leaveSummary = $this->leaveSummaryService
        ->forEmployeeAndPeriod($employee, $run->period_start, $run->period_end);

    $components = $this->salaryComponentResolver
        ->resolve($assignment, $attendance, $run);

    $gross = $components->earnings()->sum('amount');
    $deductions = $components->employeeDeductions()->sum('amount');
    $employerContribution = $components->employerContributions()->sum('amount');

    $netPay = $gross - $deductions;
    $totalCtc = $gross + $employerContribution;

    return $this->payrollEntryRepository->saveFinalCalculation(
        employee: $employee,
        run: $run,
        assignment: $assignment,
        attendance: $attendance,
        leaveSummary: $leaveSummary,
        components: $components,
        gross: $gross,
        deductions: $deductions,
        netPay: $netPay,
        employerContribution: $employerContribution,
        totalCtc: $totalCtc
    );
}
```

The exact class names may be changed to match the existing application structure.

---

## 14. PDF Generation Requirements

Generate the payslip from a dedicated Blade template and a server-side HTML-to-PDF renderer.

### Page setup

```text
Paper: A4
Orientation: Portrait
Margins: approximately 8-12 mm
Colour: black text and black borders on white background
Font: Arial, Helvetica, or another clean sans-serif font
Base font size: 9-10 px for tables
Header font size: 13-16 px
Border thickness: 1 px
```

### Visual rules

- Keep the company logo centred.
- Use compact vertical spacing.
- Use full-width bordered tables.
- Use bold text for headings, total rows, net pay, and final totals.
- Right-align all money values.
- Keep two decimal places in salary tables.
- Allow `Nil` for zero employer contributions when required by the template.
- Keep all sections on one page whenever data volume permits.
- Prevent rows from splitting badly across pages.
- Use the same component display order in monthly and YTD tables.
- Do not show edit buttons, links, or screen-only UI in the PDF.

### Suggested Blade data object

```php
[
    'company' => [...],
    'employee' => [...],
    'period' => [...],
    'attendance' => [...],
    'leave_rows' => [...],
    'earnings' => [...],
    'deductions' => [...],
    'employer_contributions' => [...],
    'totals' => [...],
    'ytd_earnings' => [...],
    'ytd_deductions' => [...],
    'ytd_totals' => [...],
]
```

The PDF view must only format values. All calculations must be completed before the view is rendered.

---

## 15. Permissions

Recommended permissions:

- `salary_component.view`
- `salary_component.manage`
- `salary_structure.view`
- `salary_structure.manage`
- `employee_salary.view`
- `employee_salary.manage`
- `payroll_run.create`
- `payroll_run.calculate`
- `payroll_run.review`
- `payroll_run.approve`
- `payroll_run.lock`
- `payslip.view_all`
- `payslip.view_own`
- `payslip.download`
- `payslip.email`

Suggested roles:

- Super Admin
- HR Admin
- Payroll Manager
- Payroll Approver
- Employee

An employee should only see their own payslip unless another permission is granted.

---

## 16. Validation Rules

Before payroll calculation:

- Payroll month and year must be unique for the selected company and payroll group.
- Period start must be before period end.
- Employee must have an active salary assignment.
- Salary assignment must be effective during the payroll period.
- Attendance must be present or manually approved.
- Component codes must be unique.
- Percentage components must have a valid base component.
- Gross earnings must not be negative.
- Deductions must not be negative unless the company allows deduction reversal.
- Net pay must not be negative without special approval.
- One employee cannot have two active payroll entries in the same run.

Before payroll lock:

- All employee entries must be calculated.
- All warnings must be resolved or approved.
- Payroll totals must match the sum of employee entries.
- The approver must be different from the preparer when maker-checker control is enabled.

---

## 17. Audit and Data Protection

Track the following events:

- Salary structure created or edited
- Employee salary assigned or revised
- Payroll calculated or recalculated
- Manual earning or deduction added
- Payroll submitted
- Payroll approved
- Payroll locked
- Payslip generated
- Payslip emailed
- Locked payroll reversed or corrected

Each audit record should store:

```text
user_id
action
entity_type
entity_id
old_values
new_values
ip_address
created_at
```

Do not permanently delete finalised payroll records through the normal user interface.

---

## 18. Acceptance Test Using the Supplied Payslip

Create a test employee and generate the February 2026 payslip.

### Expected attendance values

```text
Total Paid Days: 28
Paid Holidays: 4
LWP: 0
Present Days: 27
Weekly-Off: 4
Working Days: 24
Net Paid Days: 28
Paid Leaves: 1
```

### Expected leave values

```text
PL Eligible: 24
Carried Forward: 0
Current Month Availed: 1
Previous Used: 5
Total Availed: 6
Closing Balance: 18
```

### Expected monthly salary values

```text
Basic Salary: 13,750.00
HRA: 6,875.00
LTA: 1,375.00
Children Education Allowance: 200.00
Others: 3,500.00
Total Earnings: 25,700.00
PF: 1,800.00
Profession Tax: 150.00
Total Deductions: 1,950.00
Net Pay: 23,750.00
Employer PF: 1,800.00
Employer ESI: Nil
Total CTC: 27,500.00
```

### Expected YTD values for April 2025 to February 2026

```text
Basic Salary: 151,250.00
HRA: 75,625.00
LTA: 15,125.00
Children Education Allowance: 2,200.00
Taxable Incentive: 5,000.00
Others: 38,500.00
Gross Earnings: 287,700.00
PF: 19,800.00
Profession Tax: 1,650.00
Gross Deductions: 21,450.00
Net Pay: 266,250.00
```

The generated PDF passes the layout test when:

- All sections appear in the same order as the sample.
- The PDF is readable on one A4 page.
- Labels and totals are bold in the same places.
- All table borders are visible.
- Amounts are aligned correctly.
- No text overlaps or leaves the page.
- Monthly and YTD totals match the expected values.

---

## 19. Points That Need Business Confirmation

The payslip shows the output, but it does not fully define every payroll rule. Confirm the following before coding final formulas:

1. Is monthly salary based on calendar days, 30 days, or working days?
2. Should all earnings be prorated for LWP, or only selected components?
3. Is PF fixed at Rs. 1,800 or calculated from PF wages?
4. Is employer PF always equal to employee PF?
5. What are the ESI eligibility and calculation rules?
6. Is Profession Tax fixed or slab-based?
7. Does `Paid Holidays: 4` mean public holidays, paid weekly offs, or another attendance field?
8. How is `Previous Used` leave calculated?
9. Can leave be carried forward, and what is the yearly limit?
10. Should the payslip mask Aadhaar and bank account values?
11. Should resigned employees receive a full-and-final payslip in the same format?
12. Should arrears, bonus, incentive, reimbursement, loan, and TDS appear in the same table?
13. Should YTD totals use only approved payroll or only locked payroll?
14. Is the financial year always April to March?
15. Should zero-value components be hidden or displayed as `Nil`?

These items should be stored as company payroll settings wherever possible.

---

## 20. Recommended Development Order

### Phase 1: Core setup

- Salary components
- Salary structures
- Employee salary assignment
- Effective-dated salary revisions

### Phase 2: Payroll engine

- Attendance and leave summary
- Payroll run
- Component calculation
- Earnings, deductions, net pay, and CTC
- YTD calculation

### Phase 3: Payslip

- Exact Blade layout
- PDF generation
- Individual and bulk download
- Employee self-service view

### Phase 4: Controls

- Approval and locking
- Audit logs
- Permissions
- Email delivery
- Reversal and adjustment handling

### Phase 5: Testing

- Unit tests for formulas
- Feature tests for payroll workflow
- PDF visual comparison
- Sample payslip acceptance test
- Security and permission tests

---

## 21. Final Implementation Rule

The payslip must be generated from stored, finalised payroll data. It must never calculate salary directly inside the PDF template.

The correct sequence is:

```text
Master Data
    -> Attendance and Leave Summary
    -> Salary Rules
    -> Payroll Calculation
    -> Review and Approval
    -> Locked Payroll Snapshot
    -> Payslip PDF
```

This structure will reproduce the supplied payslip while keeping the salary module reliable, auditable, and ready for future salary components.
