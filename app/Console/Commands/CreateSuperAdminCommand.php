<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class CreateSuperAdminCommand extends Command
{
    protected $signature = 'hrms:create-super-admin
        {--name= : Full name of the super admin}
        {--email= : Email address of the super admin}
        {--password= : Password for the super admin}';

    protected $description = 'Create or promote a user to the super_admin access level';

    public function handle(): int
    {
        $nameOption = $this->option('name');
        $emailOption = $this->option('email');
        $passwordOption = $this->option('password');

        $name = trim((string) ($nameOption !== null ? $nameOption : $this->ask('Name', 'Super Admin')));
        $email = strtolower(trim((string) ($emailOption !== null ? $emailOption : $this->ask('Email address'))));
        $password = (string) ($passwordOption !== null ? $passwordOption : $this->secret('Password'));

        $minPasswordLength = app()->isProduction() ? 12 : 8;

        $validator = Validator::make(
            [
                'name' => $name,
                'email' => $email,
                'password' => $password,
            ],
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255'],
                'password' => ['required', 'string', "min:{$minPasswordLength}"],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $validated = $validator->validated();

        $user = User::query()->updateOrCreate(
            ['email' => $validated['email']],
            [
                'name' => $validated['name'],
                'password' => Hash::make($validated['password']),
                'access_level' => 'super_admin',
            ]
        );

        $this->info("Super admin [{$user->email}] configured successfully.");

        return self::SUCCESS;
    }
}
