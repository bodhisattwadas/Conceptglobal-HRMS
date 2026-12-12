<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users')
            && ! Schema::hasIndex('users', ['desktop_api_token_hash'])
            && ! Schema::hasIndex('users', 'users_desktop_api_token_hash_index')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->index('desktop_api_token_hash', 'users_desktop_api_token_hash_index');
            });
        }

        if (Schema::hasTable('payroll_payslips')) {
            Schema::table('payroll_payslips', function (Blueprint $table): void {
                if (! Schema::hasIndex('payroll_payslips', ['payroll_payslip_batch_id', 'employee_id'])
                    && ! Schema::hasIndex('payroll_payslips', 'payroll_payslips_batch_employee_index')) {
                    $table->index(['payroll_payslip_batch_id', 'employee_id'], 'payroll_payslips_batch_employee_index');
                }

                if (! Schema::hasIndex('payroll_payslips', ['employee_id', 'date_to'])
                    && ! Schema::hasIndex('payroll_payslips', 'payroll_payslips_employee_date_to_index')) {
                    $table->index(['employee_id', 'date_to'], 'payroll_payslips_employee_date_to_index');
                }
            });
        }

        if (Schema::hasTable('payroll_contracts')
            && ! Schema::hasIndex('payroll_contracts', ['employee_id', 'state'])
            && ! Schema::hasIndex('payroll_contracts', 'payroll_contracts_employee_state_index')) {
            Schema::table('payroll_contracts', function (Blueprint $table): void {
                $table->index(['employee_id', 'state'], 'payroll_contracts_employee_state_index');
            });
        }

        if (Schema::hasTable('leave_requests')
            && ! Schema::hasIndex('leave_requests', ['employee_id', 'status', 'from_date', 'to_date'])
            && ! Schema::hasIndex('leave_requests', 'leave_requests_employee_status_dates_index')) {
            Schema::table('leave_requests', function (Blueprint $table): void {
                $table->index(['employee_id', 'status', 'from_date', 'to_date'], 'leave_requests_employee_status_dates_index');
            });
        }

        if (Schema::hasTable('payroll_salary_structures')
            && ! Schema::hasIndex('payroll_salary_structures', ['reference'], 'unique')
            && ! Schema::hasIndex('payroll_salary_structures', 'payroll_salary_structures_reference_unique')) {
            Schema::table('payroll_salary_structures', function (Blueprint $table): void {
                $table->unique('reference', 'payroll_salary_structures_reference_unique');
            });
        }

        if (Schema::hasTable('payroll_salary_rules')
            && ! Schema::hasIndex('payroll_salary_rules', ['code'], 'unique')
            && ! Schema::hasIndex('payroll_salary_rules', 'payroll_salary_rules_code_unique')) {
            Schema::table('payroll_salary_rules', function (Blueprint $table): void {
                $table->unique('code', 'payroll_salary_rules_code_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payroll_salary_rules')
            && Schema::hasIndex('payroll_salary_rules', 'payroll_salary_rules_code_unique')) {
            Schema::table('payroll_salary_rules', function (Blueprint $table): void {
                $table->dropUnique('payroll_salary_rules_code_unique');
            });
        }

        if (Schema::hasTable('payroll_salary_structures')
            && Schema::hasIndex('payroll_salary_structures', 'payroll_salary_structures_reference_unique')) {
            Schema::table('payroll_salary_structures', function (Blueprint $table): void {
                $table->dropUnique('payroll_salary_structures_reference_unique');
            });
        }

        if (Schema::hasTable('leave_requests')
            && Schema::hasIndex('leave_requests', 'leave_requests_employee_status_dates_index')) {
            Schema::table('leave_requests', function (Blueprint $table): void {
                $table->dropIndex('leave_requests_employee_status_dates_index');
            });
        }

        if (Schema::hasTable('payroll_contracts')
            && Schema::hasIndex('payroll_contracts', 'payroll_contracts_employee_state_index')) {
            Schema::table('payroll_contracts', function (Blueprint $table): void {
                $table->dropIndex('payroll_contracts_employee_state_index');
            });
        }

        if (Schema::hasTable('payroll_payslips')) {
            Schema::table('payroll_payslips', function (Blueprint $table): void {
                if (Schema::hasIndex('payroll_payslips', 'payroll_payslips_employee_date_to_index')) {
                    $table->dropIndex('payroll_payslips_employee_date_to_index');
                }

                if (Schema::hasIndex('payroll_payslips', 'payroll_payslips_batch_employee_index')) {
                    $table->dropIndex('payroll_payslips_batch_employee_index');
                }
            });
        }

        if (Schema::hasTable('users')
            && Schema::hasIndex('users', 'users_desktop_api_token_hash_index')) {
            Schema::table('users', function (Blueprint $table): void {
                $table->dropIndex('users_desktop_api_token_hash_index');
            });
        }
    }
};
