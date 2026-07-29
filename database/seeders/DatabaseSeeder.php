<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        User::query()->updateOrCreate(
            ['email' => 'admin@horilla.test'],
            [
                'name' => 'Concept Admin',
                'password' => Hash::make('password'),
                'access_level' => 'super_admin',
            ]
        );

        ->call(StandardLeaveTypeSeeder::class);
        ->call(PayrollDemoSeeder::class);
    }
}

