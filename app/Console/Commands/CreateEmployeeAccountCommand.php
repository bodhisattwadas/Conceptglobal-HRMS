<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeWorkInformation;
use App\Models\JobPosition;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateEmployeeAccountCommand extends Command
{
    protected $signature = 'hrms:create-employee
        {--first-name= : First name of the employee}
        {--last-name= : Last name of the employee}
        {--email= : Login and employee email address}
        {--password= : Password for the employee account (generated if omitted)}
        {--badge-id= : Optional badge ID}
        {--department= : Optional existing department name}
        {--company= : Optional existing company name}
        {--job-position= : Optional existing job position name}
        {--reset-password : Allow resetting password and revoking tokens/sessions for an existing eligible employee user}';

    protected $description = 'Provision a non-admin employee account or reset an eligible existing employee account';

    public function handle(AuditLogger $auditLogger): int
    {
        $emailOption = $this->option('email');
        if ($emailOption === null && $this->input->isInteractive() && ! app()->runningUnitTests()) {
            $emailOption = $this->ask('Email address');
        }
        $email = strtolower(trim((string) ($emailOption ?? '')));

        $emailValidator = Validator::make(
            ['email' => $email],
            ['email' => ['required', 'string', 'email', 'max:255']]
        );

        if ($emailValidator->fails()) {
            foreach ($emailValidator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $resetPassword = (bool) $this->option('reset-password');

        $existingUser = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        $existingEmployee = Employee::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if ($existingUser !== null && $existingEmployee !== null) {
            if ($existingEmployee->user_id !== null && $existingEmployee->user_id !== $existingUser->id) {
                $this->error("Employee [{$existingEmployee->email}] is already linked to a different user account.");

                return self::FAILURE;
            }
        }

        if ($existingUser !== null && $existingEmployee === null) {
            $existingEmployee = $existingUser->employee;
        } elseif ($existingEmployee !== null && $existingUser === null && $existingEmployee->user_id !== null) {
            $existingUser = User::query()->find($existingEmployee->user_id);
        }

        if ($existingUser !== null && $existingEmployee !== null) {
            $linkedEmployee = $existingUser->employee;
            if ($linkedEmployee !== null && $linkedEmployee->id !== $existingEmployee->id) {
                $this->error("User [{$existingUser->email}] is already linked to a different employee record.");

                return self::FAILURE;
            }
        }

        if ($existingUser !== null) {
            if ($existingUser->access_level === 'super_admin') {
                $this->error("Refusing to modify super_admin user [{$existingUser->email}].");

                return self::FAILURE;
            }

            $hasModulePermissions = collect($existingUser->module_permissions ?? [])
                ->filter(fn (mixed $permission): bool => filled($permission))
                ->isNotEmpty();

            if ($hasModulePermissions) {
                $this->error("Refusing to modify user [{$existingUser->email}] with existing module_permissions.");

                return self::FAILURE;
            }

            if ($existingUser->access_level !== 'employee') {
                $this->error("Refusing to modify user [{$existingUser->email}] with unsupported access_level [{$existingUser->access_level}].");

                return self::FAILURE;
            }
        }

        if ($existingEmployee !== null && $existingEmployee->is_active === false) {
            $this->error("Refusing to provision or reactivate inactive employee [{$existingEmployee->email}].");

            return self::FAILURE;
        }

        if ($existingUser !== null && ! $resetPassword) {
            $this->error("User [{$existingUser->email}] already exists. Pass --reset-password to reset credentials.");

            return self::FAILURE;
        }

        $firstNameOption = $this->option('first-name');
        if ($firstNameOption === null && $existingEmployee === null && $this->input->isInteractive() && ! app()->runningUnitTests()) {
            $firstNameOption = $this->ask('First name');
        }

        $firstName = $firstNameOption !== null
            ? trim((string) $firstNameOption)
            : ($existingEmployee?->first_name ?? '');

        $lastNameOption = $this->option('last-name');

        if ($lastNameOption !== null) {
            $trimmedLastName = trim((string) $lastNameOption);
            $lastName = $trimmedLastName !== '' ? $trimmedLastName : null;
        } else {
            $lastName = $existingEmployee?->last_name;
        }

        $badgeIdOption = $this->option('badge-id');
        if ($badgeIdOption !== null) {
            $trimmedBadgeId = trim((string) $badgeIdOption);
            $badgeId = $trimmedBadgeId !== '' ? $trimmedBadgeId : null;
        } else {
            $badgeId = $existingEmployee?->badge_id;
        }

        $passwordOption = $this->option('password');
        $minPasswordLength = app()->isProduction() ? 12 : 8;

        $rules = [
            'first_name' => ['required', 'string', 'max:200'],
            'last_name' => ['nullable', 'string', 'max:200'],
            'badge_id' => ['nullable', 'string', 'max:50'],
        ];

        $inputData = [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'badge_id' => $badgeId,
        ];

        if ($passwordOption !== null) {
            $rules['password'] = ['required', 'string', "min:{$minPasswordLength}"];
            $inputData['password'] = (string) $passwordOption;
        }

        $validator = Validator::make($inputData, $rules);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $plainPassword = $passwordOption !== null
            ? (string) $passwordOption
            : Str::password(16, true, true, true, false);

        $company = null;
        $companyOption = $this->option('company');
        if ($companyOption !== null) {
            $companyName = trim((string) $companyOption);
            if ($companyName === '') {
                $this->error('Company name cannot be empty.');

                return self::FAILURE;
            }

            $company = Company::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($companyName)])
                ->first();

            if ($company === null) {
                $this->error("Company [{$companyName}] was not found.");

                return self::FAILURE;
            }
        }

        $department = null;
        $departmentOption = $this->option('department');
        if ($departmentOption !== null) {
            $departmentName = trim((string) $departmentOption);
            if ($departmentName === '') {
                $this->error('Department name cannot be empty.');

                return self::FAILURE;
            }

            $department = Department::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($departmentName)])
                ->first();

            if ($department === null) {
                $this->error("Department [{$departmentName}] was not found.");

                return self::FAILURE;
            }
        }

        $jobPosition = null;
        $jobPositionOption = $this->option('job-position');
        if ($jobPositionOption !== null) {
            $jobPositionName = trim((string) $jobPositionOption);
            if ($jobPositionName === '') {
                $this->error('Job position name cannot be empty.');

                return self::FAILURE;
            }

            $jobPositionQuery = JobPosition::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($jobPositionName)]);

            if ($department !== null) {
                $jobPositionQuery->where('department_id', $department->id);
            }

            $jobPosition = $jobPositionQuery->first();

            if ($jobPosition === null) {
                $message = $department !== null
                    ? "Job position [{$jobPositionName}] was not found in department [{$department->name}]."
                    : "Job position [{$jobPositionName}] was not found.";
                $this->error($message);

                return self::FAILURE;
            }
        }

        $fullName = trim($firstName.' '.($lastName ?? ''));
        $fullName = $fullName !== '' ? $fullName : $email;

        $oldValues = ($existingUser !== null || $existingEmployee !== null)
            ? [
                'user_existed' => $existingUser !== null,
                'employee_existed' => $existingEmployee !== null,
                'email' => $existingUser?->email ?? $existingEmployee?->email,
                'access_level' => $existingUser?->access_level,
            ]
            : null;

        /** @var array{user: User, employee: Employee} $provisioned */
        $provisioned = DB::transaction(function () use (
            $auditLogger,
            $existingUser,
            $existingEmployee,
            $email,
            $fullName,
            $firstName,
            $lastName,
            $badgeId,
            $plainPassword,
            $passwordOption,
            $company,
            $department,
            $jobPosition,
            $oldValues
        ): array {
            $user = $existingUser ?? new User;
            $user->forceFill([
                'name' => $fullName,
                'email' => $email,
                'password' => Hash::make($plainPassword),
                'access_level' => 'employee',
                'module_permissions' => [],
            ]);

            if ($existingUser !== null) {
                $user->forceFill([
                    'remember_token' => null,
                    'desktop_api_token_hash' => null,
                    'desktop_api_token_last_used_at' => null,
                ]);
            }

            $user->save();

            if ($existingUser !== null) {
                $this->revokeDatabaseSessions($user);
            }

            $employee = $existingEmployee ?? new Employee;
            $employee->forceFill([
                'user_id' => $user->id,
                'badge_id' => $badgeId,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email,
                'is_active' => true,
            ])->save();

            $workInfo = $employee->workInformation ?? new EmployeeWorkInformation(['employee_id' => $employee->id]);
            $workInfo->employee_id = $employee->id;
            if (! $workInfo->exists) {
                $workInfo->email = $email;
            }
            $workInfo->is_active = true;

            if ($company !== null) {
                $workInfo->company_id = $company->id;
            }
            if ($department !== null) {
                $workInfo->department_id = $department->id;
            }
            if ($jobPosition !== null) {
                $workInfo->job_position_id = $jobPosition->id;
            }

            $workInfo->save();

            $auditLogger->log(
                'employee.account_provisioned',
                $employee,
                $oldValues,
                [
                    'user_id' => $user->id,
                    'employee_id' => $employee->id,
                    'email' => $user->email,
                    'access_level' => 'employee',
                    'module_permissions' => [],
                    'company_id' => $workInfo->company_id,
                    'department_id' => $workInfo->department_id,
                    'job_position_id' => $workInfo->job_position_id,
                    'password_reset' => $existingUser !== null,
                    'generated_password' => $passwordOption === null,
                ]
            );

            return [
                'user' => $user,
                'employee' => $employee,
            ];
        });

        $this->info('Employee account provisioned successfully.');
        $this->line("Email: {$provisioned['user']->email}");
        $this->line("Password: {$plainPassword}");

        return self::SUCCESS;
    }

    private function revokeDatabaseSessions(User $user): void
    {
        $sessionTable = (string) config('session.table', 'sessions');
        $sessionConnection = config('session.connection');
        $schema = $sessionConnection ? Schema::connection($sessionConnection) : Schema::getFacadeRoot();

        if ((config('session.driver') === 'database' || $schema->hasTable($sessionTable)) && $schema->hasTable($sessionTable)) {
            DB::connection($sessionConnection)
                ->table($sessionTable)
                ->where('user_id', $user->id)
                ->delete();
        }
    }
}
