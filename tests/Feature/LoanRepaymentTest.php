<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoanRepaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_approved_loan_installment_accepts_partial_and_final_repayments(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));

        $employee = Employee::create([
            'first_name' => 'Loan',
            'last_name' => 'Employee',
            'email' => 'loan-employee@example.test',
            'is_active' => true,
        ]);

        $loan = EmployeeLoan::create([
            'loan_number' => 'LO/TEST',
            'employee_id' => $employee->id,
            'request_date' => '2026-07-08',
            'loan_amount' => 1000,
            'number_of_installments' => 1,
            'payment_start_date' => '2026-08-01',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 1000,
            'total_paid_amount' => 0,
            'balance_amount' => 1000,
        ]);

        $installment = $loan->installments()->create([
            'installment_no' => 1,
            'payment_date' => '2026-08-01',
            'amount' => 1000,
            'paid_amount' => 0,
            'remaining_amount' => 1000,
            'status' => 'pending',
        ]);

        $this->post(route('loans.installments.repayments.store', $installment), [
            'amount' => 400,
            'paid_date' => '2026-08-05',
            'payment_method' => 'bank_transfer',
            'payment_reference' => 'UTR-001',
        ])->assertSessionHas('status', 'Repayment recorded.');

        $this->assertDatabaseHas('employee_loan_installments', [
            'id' => $installment->id,
            'status' => 'partial',
            'paid_amount' => 400,
            'remaining_amount' => 600,
            'payment_reference' => 'UTR-001',
        ]);

        $this->assertDatabaseHas('employee_loans', [
            'id' => $loan->id,
            'status' => 'approved',
            'total_paid_amount' => 400,
            'balance_amount' => 600,
        ]);

        $this->post(route('loans.installments.repayments.store', $installment->fresh()), [
            'amount' => 600,
            'paid_date' => '2026-08-10',
            'payment_method' => 'salary_deduction',
        ])->assertSessionHas('status', 'Repayment recorded.');

        $this->assertDatabaseHas('employee_loan_installments', [
            'id' => $installment->id,
            'status' => 'paid',
            'paid_amount' => 1000,
            'remaining_amount' => 0,
        ]);

        $this->assertDatabaseHas('employee_loans', [
            'id' => $loan->id,
            'status' => 'paid',
            'total_paid_amount' => 1000,
            'balance_amount' => 0,
        ]);
    }

    public function test_loan_reporting_pdf_can_be_downloaded(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));

        $employee = Employee::create([
            'first_name' => 'Pdf',
            'last_name' => 'Employee',
            'email' => 'pdf-loan-employee@example.test',
            'is_active' => true,
        ]);

        $loan = EmployeeLoan::create([
            'loan_number' => 'LO/PDF',
            'employee_id' => $employee->id,
            'request_date' => '2026-07-08',
            'loan_amount' => 1200,
            'number_of_installments' => 2,
            'payment_start_date' => '2026-08-01',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 1200,
            'total_paid_amount' => 500,
            'balance_amount' => 700,
        ]);

        $loan->installments()->create([
            'installment_no' => 1,
            'payment_date' => '2026-08-01',
            'amount' => 600,
            'paid_amount' => 500,
            'remaining_amount' => 100,
            'status' => 'partial',
            'paid_date' => '2026-08-05',
        ]);

        $response = $this->get(route('loans.reporting.pdf'));

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));
        $this->assertStringContainsString('loan-report-', $response->headers->get('content-disposition'));
    }
    public function test_individual_loan_report_pdf_can_be_downloaded(): void
    {
        $this->actingAs(User::factory()->create(['access_level' => 'super_admin']));

        $employee = Employee::create([
            'first_name' => 'Individual',
            'last_name' => 'Loan',
            'email' => 'individual-loan@example.test',
            'is_active' => true,
        ]);

        $loan = EmployeeLoan::create([
            'loan_number' => 'LO/IND',
            'employee_id' => $employee->id,
            'request_date' => '2026-07-08',
            'loan_amount' => 900,
            'number_of_installments' => 3,
            'payment_start_date' => '2026-08-01',
            'currency_code' => 'INR',
            'status' => 'approved',
            'total_amount' => 900,
            'total_paid_amount' => 300,
            'balance_amount' => 600,
        ]);

        $loan->installments()->create([
            'installment_no' => 1,
            'payment_date' => '2026-08-01',
            'amount' => 300,
            'paid_amount' => 300,
            'remaining_amount' => 0,
            'status' => 'paid',
            'paid_date' => '2026-08-05',
            'payment_method' => 'salary_deduction',
            'payment_reference' => 'PAY-001',
        ]);

        $response = $this->get(route('loans.report.pdf', $loan));

        $response->assertOk();
        $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));
        $this->assertStringContainsString('loan-report-LO-IND.pdf', $response->headers->get('content-disposition'));
    }
}

