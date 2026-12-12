<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\JobPosition;
use Illuminate\Database\Seeder;

class AccountingEmployeesSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('AccountingEmployeesSeeder cannot run in production.');
        }

        $department = Department::firstOrCreate(
            ['name' => 'Accounting'],
            ['is_active' => true]
        );

        $company = Company::firstOrCreate(
            ['name' => 'Sample Accounting Org'],
            ['is_active' => true]
        );

        $department->companies()->syncWithoutDetaching([$company->id]);

        $positions = collect(['Director', 'VP', 'Sr. Acc. Mgr', 'HR. Exc'])
            ->mapWithKeys(function (string $name) use ($department, $company): array {
                $position = JobPosition::firstOrCreate(
                    ['department_id' => $department->id, 'name' => $name],
                    ['is_active' => true]
                );

                $position->companies()->syncWithoutDetaching([$company->id]);

                return [$name => $position];
            });

        $employees = [
            ['Aarav', 'Mehta', 'employee01@hrms.example', 'Director'],
            ['Neha', 'Verma', 'employee02@hrms.example', 'VP'],
            ['Rohan', 'Kapoor', 'employee03@hrms.example', 'Sr. Acc. Mgr'],
            ['Vikram', 'Nair', 'employee04@hrms.example', 'Sr. Acc. Mgr'],
            ['Pooja', 'Iyer', 'employee05@hrms.example', 'HR. Exc'],
            ['Kavita', 'Patel', 'employee06@hrms.example', null],
            ['Sneha', 'Rao', 'employee07@hrms.example', null],
            ['Arjun', 'Menon', 'employee08@hrms.example', null],
            ['Dev', 'Sharma', 'employee09@hrms.example', null],
            ['Tanya', 'Joshi', 'employee10@hrms.example', null],
            ['Karan', 'Bhatia', 'employee11@hrms.example', null],
            ['Nikhil', 'Malhotra', 'employee12@hrms.example', null],
            ['Riya', 'Kulkarni', 'employee13@hrms.example', null],
            ['Meera', 'Desai', 'employee14@hrms.example', null],
            ['Aditya', 'Saxena', 'employee15@hrms.example', null],
            ['Pranav', 'Tiwari', 'employee16@hrms.example', null],
            ['Ananya', 'Chopra', 'employee17@hrms.example', null],
            ['Siddharth', 'Banerjee', 'employee18@hrms.example', null],
        ];

        foreach ($employees as [$firstName, $lastName, $email, $positionName]) {
            $employee = Employee::updateOrCreate(
                ['email' => $email],
                [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'is_active' => true,
                    'card_color' => '#6f42c1',
                ]
            );

            EmployeeWorkInformation::updateOrCreate(
                ['employee_id' => $employee->id],
                [
                    'company_id' => $company->id,
                    'department_id' => $department->id,
                    'job_position_id' => $positionName ? $positions[$positionName]->id : null,
                    'email' => $email,
                    'employment_type' => 'Permanent',
                    'is_active' => true,
                ]
            );
        }
    }
}
