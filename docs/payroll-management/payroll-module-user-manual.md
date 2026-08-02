# Payroll Module User Manual

This manual explains how to configure and use the Payroll module in this Laravel HRMS. It is written for HR/admin users who need to maintain employee salary data, generate monthly payslips, and download payslip PDFs.

## 1. What the Payroll Module Does

The Payroll module helps you:

- Define salary components such as Basic, HRA, PF, Professional Tax, and employer contributions.
- Group salary components into salary structures for different employee categories.
- Assign employees to payroll contracts and salary structures.
- Generate monthly payslips in batches for all employees.
- Download a payslip PDF for each employee.
- Show the correct company name, address, and logo on the payslip from the employee's assigned company.

## 2. Before Running Payroll

Before generating salary slips, confirm these setup items.

### 2.1 Organization Setup

Go to `Organization > Companies`.

For each company, maintain:

- Name
- City, state, country, ZIP
- Address
- Logo
- Active status

Example:

| Field | Example |
|---|---|
| Name | EYO SOLUTIONS INDIA LLP |
| City | Kolkata |
| Country | India |
| Address | Kolkata, India |
| Logo | `eyo-logo.png` |
| Active | Yes |

The payslip header uses the company assigned to the employee under employee work information. If the employee belongs to `Concept Global`, the payslip shows `Concept Global`. If the employee belongs to `EYO SOLUTIONS INDIA LLP`, the payslip shows that company.

### 2.2 Employee Setup

Go to `Employees > Edit Employee` and complete the payroll-related information.

Important employee details used on the payslip:

- Employee code or badge ID
- Full name
- Email and mobile
- Gender
- Date of birth
- Permanent address
- Company
- Department
- Job position/designation
- Date of joining
- Bank name
- Bank account number
- PAN
- PF account number
- UAN
- ESI account number
- Aadhaar number
- Salary structure reference, if not using a contract

Example:

| Field | Example |
|---|---|
| Employee Name | Bodhi Test |
| Employee Code | EYO-001 |
| Company | EYO SOLUTIONS INDIA LLP |
| Designation | Laravel Developer |
| DOJ | 01/02/2026 |
| PAN | ABCDE1234F |
| UAN | 100200300400 |
| Bank Name | HDFC Bank |
| Bank A/c No. | 1234567890 |

## 3. Payroll Navigation Tabs

The Payroll top navigation contains these tabs:

| Tab | Purpose |
|---|---|
| Employee Payslips | List/create employee payroll contracts. Contracts connect employees to salary structures. |
| Payslips Batches | Create a monthly payroll run and generate payslips for employees. |
| Configuration | Create and edit salary structures. |
| Salary Rules | Create salary components such as Basic, HRA, PF, PT, ESI. |
| Contribution Registers | Group statutory deductions/contributions such as PF, ESI, PT, TDS. |
| Payroll Settings | Default currency, working days, working hours, and payroll inclusion settings. |

## 4. Contribution Registers

Path: `Payroll > Contribution Registers`

Contribution registers are labels used to group payroll components for reporting or statutory tracking.

Common examples:

| Name | Code | Used For |
|---|---|---|
| Provident Fund | PF | Employee PF deduction and employer PF contribution |
| Employee State Insurance | ESI | ESI deduction/contribution |
| Professional Tax | PT | Professional tax deduction |
| Tax Deducted at Source | TDS | Income tax/TDS deductions |

How to create one:

1. Open `Payroll > Contribution Registers`.
2. Enter `Register name`, for example `Provident Fund`.
3. Enter `Code`, for example `PF`.
4. Click `Create`.

Use the register code when creating a salary rule that belongs to that register.

## 5. Salary Rules

Path: `Payroll > Salary Rules`

A salary rule is one salary component. It can be an earning, deduction, employer contribution, or information-only item.

### 5.1 Important Fields

| Field | Meaning | Example |
|---|---|---|
| Name | Display name of the component | House Rent Allowance |
| Code | Short unique code used by percentage rules | HRA |
| Sequence | Calculation/display order. Lower numbers run first. | 20 |
| Condition | Human-readable condition note | Always True |
| Component Type | Where the rule appears | Earning |
| Calculation Type | How amount is calculated | Percentage of Rule |
| Fixed Amount | Amount for fixed rules | 13750 |
| Percentage | Percentage for percentage rules | 50 |
| Base Rule Code | Rule code used as base | BASIC |
| Active | Whether the rule is usable | Yes |
| Appears on Payslip | Whether to print on payslip | Yes |
| Show in Paid Summary | Whether to include in the salary-paid summary | Yes |
| Show in CTC | Whether to include in CTC displays | Depends on rule |
| Contribution Register | PF/ESI/PT/TDS grouping | PF |
| Formula Notes | Notes only, not executable code | HRA is 50% of BASIC |

Important: The `Formula Notes` field is not executed as Python. This is a Laravel application. Salary calculation is handled by Laravel/PHP using `Calculation Type`, `Fixed Amount`, `Percentage`, and `Base Rule Code`. The old label may mention Python code in some screens, but it should be treated as notes/documentation only.

### 5.2 Sequence Explained

`Sequence` controls the order of calculation and display.

Example:

| Rule | Code | Sequence | Why |
|---|---|---:|---|
| Basic Salary | BASIC | 10 | Must calculate first because other rules depend on it. |
| House Rent Allowance | HRA | 20 | Uses BASIC as base. |
| LTA | LTA | 30 | Independent earning. |
| PF | PF | 100 | Deduction after earnings. |
| Professional Tax | PT | 110 | Deduction after earnings. |

If HRA is 50% of BASIC, BASIC must have a lower sequence than HRA.

### 5.3 Example Salary Rules

#### Basic Salary

| Field | Value |
|---|---|
| Name | Basic Salary |
| Code | BASIC |
| Sequence | 10 |
| Component Type | Earning |
| Calculation Type | Fixed Amount |
| Fixed Amount | 13750 |
| Appears on Payslip | Yes |
| Show in Paid Summary | Yes |

#### HRA

| Field | Value |
|---|---|
| Name | HRA |
| Code | HRA |
| Sequence | 20 |
| Component Type | Earning |
| Calculation Type | Percentage of Rule |
| Percentage | 50 |
| Base Rule Code | BASIC |
| Formula Notes | HRA is 50% of BASIC |

If BASIC is `13,750`, HRA becomes `6,875`.

#### PF Deduction

| Field | Value |
|---|---|
| Name | PF |
| Code | PF |
| Sequence | 100 |
| Component Type | Employee Deduction |
| Calculation Type | Fixed Amount |
| Fixed Amount | 1800 |
| Contribution Register | PF |

#### Professional Tax

| Field | Value |
|---|---|
| Name | Profession Tax |
| Code | PT |
| Sequence | 110 |
| Component Type | Employee Deduction |
| Calculation Type | Fixed Amount |
| Fixed Amount | 150 |
| Contribution Register | PT |

#### Employer PF

| Field | Value |
|---|---|
| Name | Employer's Provident Fund |
| Code | ER_PF |
| Sequence | 200 |
| Component Type | Employer Contribution |
| Calculation Type | Fixed Amount |
| Fixed Amount | 1800 |
| Contribution Register | PF |
| Appears on Payslip | Yes |
| Show in CTC | Yes |

## 6. Salary Structures

Path: `Payroll > Configuration`

A salary structure is a set of salary rules for a group/category of employees.

Examples:

| Structure Name | Reference | Suitable For |
|---|---|---|
| EYO Standard | EYO-STD | Regular EYO employees |
| Concept Global Standard | CG-STD | Concept Global employees |
| Intern Structure | INTERN | Interns/stipend employees |
| Senior Structure | SENIOR | Senior employees with different Basic/HRA values |

### 6.1 Create a Salary Structure

1. Open `Payroll > Configuration`.
2. Click `Create`.
3. Fill `Name`, for example `EYO Standard`.
4. Fill `Reference`, for example `EYO-STD`.
5. Under `Salary Components`, select the rules to use.
6. Override amounts where required.
7. Save.

### 6.2 Example: EYO Standard Structure

| Rule | Calculation | Amount/Percent | Base Rule | Sequence |
|---|---|---:|---|---:|
| Basic Salary | Fixed | 13750 | | 10 |
| HRA | Percentage | 50 | BASIC | 20 |
| LTA | Fixed | 1375 | | 30 |
| Children Education Allowance | Fixed | 200 | | 40 |
| Others | Fixed | 3500 | | 50 |
| PF | Fixed | 1800 | | 100 |
| Profession Tax | Fixed | 150 | | 110 |
| Employer PF | Fixed | 1800 | | 200 |

Monthly example:

| Item | Amount |
|---|---:|
| Basic Salary | 13,750.00 |
| HRA | 6,875.00 |
| LTA | 1,375.00 |
| Children Education Allowance | 200.00 |
| Others | 3,500.00 |
| Gross Earnings | 25,700.00 |
| PF | 1,800.00 |
| Profession Tax | 150.00 |
| Total Deductions | 1,950.00 |
| Net Pay | 23,750.00 |

## 7. Employee Payslips / Contracts

Path: `Payroll > Employee Payslips`

In this module, the first Payroll tab is used to create employee payroll contracts. A contract assigns a salary structure to an employee for a date range.

### 7.1 Why Contracts Matter

When a payslip is generated, the system looks for the employee's active payroll contract for the payslip period. If a matching contract exists, its salary structure is used.

A contract is considered active for a payslip when:

- Contract start date is blank or before/equal to payslip end date.
- Contract end date is blank or after/equal to payslip start date.
- Contract state is not `cancelled` or `expired`.

If no contract exists, the system can fall back to the employee's salary structure reference in employee payroll details, then to the default available structure.

### 7.2 Create a Contract

1. Open `Payroll > Employee Payslips`.
2. Click `Create`.
3. Select the employee.
4. Enter contract details.
5. Select salary structure reference.
6. Save.

Example:

| Field | Value |
|---|---|
| Contract Name | Bodhi Test - FY 2026-27 |
| Employee | Bodhi Test |
| Start Date | 2026-04-01 |
| End Date | 2027-03-31 |
| Notice Period | 30 |
| Employee Category | Regular |
| Salary Structure | EYO-STD |
| Salary Structure Type | Employee |
| Working Schedule | Standard 40 Hours/week/Monthly |
| HR Responsible | HR Admin |
| State | running |

## 8. Payslip Batches

Path: `Payroll > Payslips Batches`

A payslip batch is one payroll run for a date range. Example: August 2026 payroll for all employees.

### 8.1 Create a Batch

1. Open `Payroll > Payslips Batches`.
2. Click `Create`.
3. Fill batch name and dates.
4. Save.

Example:

| Field | Value |
|---|---|
| Batch Name | August 2026 Salary |
| Date From | 2026-08-01 |
| Date To | 2026-08-31 |
| Credit Note | No |

### 8.2 Compute Payslips

After saving the batch:

1. Open the batch detail page.
2. Click `Compute Payslips`.
3. The system creates one payslip for each employee.
4. Each payslip stores a calculation snapshot with earnings, deductions, CTC, net pay, attendance, leave, and employee details.

Batch state changes from `draft` to `computed`.

### 8.3 Approve Payslips

After checking generated slips:

1. Click `Approve Payslips`.
2. All payslips in the batch become `approved`.
3. Batch state becomes `approved`.

### 8.4 Close Batch

After payroll is final:

1. Click `Close Batch`.
2. Payslips become `done`.
3. Batch state becomes `closed`.
4. Closed batches cannot be recomputed.

### 8.5 Download Payslip PDF

On the batch detail page, each payslip row has a `Download` button.

The PDF includes:

- Company logo/name/address
- Payslip month and period
- Employee details
- Attendance summary
- Leave summary
- Monthly earnings and deductions
- Net pay and amount in words
- Employer contribution/CTC
- Miscellaneous information
- Computer-generated payslip notice

The salary-paid summary block is shown in the PDF after Miscellaneous Information. It totals actual paid salary from the last 12 months of available payslip history. If the employee has fewer than 12 months of payslips, it totals all available previous paid months plus the current month.

## 9. Payroll Settings

Path: `Payroll > Payroll Settings`

Use this tab for general payroll defaults.

| Setting | Meaning | Example |
|---|---|---|
| Default Currency | Currency used for salary values | INR |
| Working Days / Month | Default month length for payroll assumptions | 26 or 30 |
| Working Hours / Day | Standard daily work hours | 8 |
| Approval Required | Whether payroll should be approved before close | Yes |
| Include Attendance | Whether attendance data should affect payroll | Yes |
| Include Leave | Whether leave data should affect payroll | Yes |
| Include Timesheet | Whether timesheets should affect payroll | No/Yes based on policy |

Example setup for India payroll:

| Field | Value |
|---|---|
| Default Currency | INR |
| Working Days / Month | 26 |
| Working Hours / Day | 8 |
| Approval Required | Yes |
| Include Attendance | Yes |
| Include Leave | Yes |
| Include Timesheet | No |

## 10. Complete Example: Generate Payslip for a New Employee

Suppose a new employee joins and you want to generate their salary slip.

### Step 1: Create or confirm company

Go to `Organization > Companies`.

Example:

| Field | Value |
|---|---|
| Name | EYO SOLUTIONS INDIA LLP |
| Location | Kolkata, India |
| Logo | Upload company logo |
| Active | Yes |

### Step 2: Create employee

Go to `Employees > Create`.

Fill basic details, work information, bank details, and payroll details.

Minimum recommended values:

| Field | Value |
|---|---|
| First Name | Bodhi |
| Last Name | Test |
| Badge ID | EYO-001 |
| Email | bodhi.test@example.com |
| Company | EYO SOLUTIONS INDIA LLP |
| Department | Engineering |
| Job Position | Laravel Developer |
| Date Joining | 2026-08-01 |
| Bank Name | HDFC Bank |
| Bank Account | 1234567890 |
| PAN | ABCDE1234F |
| UAN | 100200300400 |

### Step 3: Create contribution registers

Go to `Payroll > Contribution Registers`.

Create:

| Name | Code |
|---|---|
| Provident Fund | PF |
| Professional Tax | PT |
| Employee State Insurance | ESI |

### Step 4: Create salary rules

Go to `Payroll > Salary Rules`.

Create rules like:

| Rule | Code | Type | Calculation | Amount/Percent | Base |
|---|---|---|---|---:|---|
| Basic Salary | BASIC | Earning | Fixed | 13750 | |
| HRA | HRA | Earning | Percentage | 50 | BASIC |
| LTA | LTA | Earning | Fixed | 1375 | |
| Others | OTHERS | Earning | Fixed | 3500 | |
| PF | PF | Deduction | Fixed | 1800 | |
| Profession Tax | PT | Deduction | Fixed | 150 | |
| Employer PF | ER_PF | Employer Contribution | Fixed | 1800 | |

### Step 5: Create salary structure

Go to `Payroll > Configuration`.

Create:

| Field | Value |
|---|---|
| Name | EYO Standard |
| Reference | EYO-STD |

Select the salary rules from Step 4 and save.

### Step 6: Create employee contract

Go to `Payroll > Employee Payslips`.

Create:

| Field | Value |
|---|---|
| Contract Name | Bodhi Test - EYO Standard |
| Employee | Bodhi Test |
| Start Date | 2026-08-01 |
| End Date | blank or 2027-03-31 |
| Employee Category | Regular |
| Salary Structure | EYO-STD |
| State | running |

### Step 7: Create monthly batch

Go to `Payroll > Payslips Batches`.

Create:

| Field | Value |
|---|---|
| Batch Name | August 2026 Salary |
| Date From | 2026-08-01 |
| Date To | 2026-08-31 |

### Step 8: Compute payslips

Open the batch and click `Compute Payslips`.

The system generates one payslip per employee, including the new employee.

### Step 9: Review and download

In the batch detail table:

1. Find the employee.
2. Check gross earnings, deductions, and net pay.
3. Click `Download` to download the PDF.

Expected sample result:

| Total | Amount |
|---|---:|
| Gross Earnings | 25,700.00 |
| Total Deductions | 1,950.00 |
| Net Pay | 23,750.00 |
| Total CTC | 27,500.00 |

### Step 10: Approve and close

After review:

1. Click `Approve Payslips`.
2. Click `Close Batch`.

Only close a batch after final verification, because closed batches cannot be computed again.

## 11. How Amount Calculation Works

The module calculates each active salary rule in sequence order.

### Fixed Amount

Example:

```text
BASIC = 13750
```

The payslip amount is exactly `13,750.00`.

### Percentage of Rule

Example:

```text
HRA = 50% of BASIC
BASIC = 13,750
HRA = 6,875
```

To configure this:

| Field | Value |
|---|---|
| Calculation Type | Percentage of Rule |
| Percentage | 50 |
| Base Rule Code | BASIC |

### Manual / Employee Override

Manual rules are available for future/override use. In the current calculation service, rules without a fixed or percentage basis should be handled carefully and should normally be configured in a structure with the amount explicitly provided.

## 12. Employee Categories and Different Salary Structures

Use salary structures and contracts to place employees into categories.

Examples:

| Employee Category | Salary Structure | Example Employees |
|---|---|---|
| Regular | EYO-STD | Full-time employees |
| Senior | SENIOR | Managers/senior developers |
| Intern | INTERN | Interns |
| Consultant | CONSULTANT | Contract consultants |

When creating a contract, fill `Employee Category` and select the matching `Salary Structure` reference.

## 13. Role-Based Access

Payroll screens are protected by authenticated access. Module access can be controlled through role/module permissions where configured in the system.

Recommended permission setup:

| Role | Suggested Access |
|---|---|
| Super Admin | Full access to all payroll tabs and settings |
| HR Manager | Contracts, batches, rules, structures, registers |
| Payroll Officer | Batches, payslip download, registers |
| Employee | Own employee portal only, no payroll configuration |

## 14. Common Problems and Fixes

### Company logo upload gives `Unknown column logo_path`

Run migrations:

```bash
php artisan migrate
```

### Payslip shows wrong company name

Check the employee's work information:

1. Open employee edit page.
2. Confirm the employee is assigned to the correct company.
3. Confirm the company name/address/logo are correct in `Organization > Companies`.
4. Download the payslip again.

### HRA is zero

Check:

- BASIC rule code is exactly `BASIC`.
- BASIC sequence is lower than HRA sequence.
- HRA `Base Rule Code` is `BASIC`.
- HRA calculation type is `Percentage of Rule`.
- HRA percentage is greater than zero.

### Payslip not generated for an employee

Check:

- Employee exists and is active in the employee list.
- Batch was computed after the employee was created.
- Batch is not closed.
- If the batch was already computed, compute it again before approval/close.

### Salary structure not applied

Check:

- Employee has an active contract for the payslip dates.
- Contract salary structure reference matches a salary structure reference exactly.
- Contract state is not `cancelled` or `expired`.

## 15. Recommended Monthly Payroll Checklist

1. Confirm organization/company details and logo.
2. Confirm employee work info, bank details, and statutory IDs.
3. Confirm salary rules are active and correctly sequenced.
4. Confirm salary structures have the right rules and amounts.
5. Confirm employee contracts are active for the payroll month.
6. Create monthly payslip batch.
7. Compute payslips.
8. Download and review sample employee payslips.
9. Approve payslips.
10. Close batch after final confirmation.

