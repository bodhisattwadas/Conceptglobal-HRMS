<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call(StandardLeaveTypeSeeder::class);

        if (app()->environment(['local', 'testing'])) {
            $password = (string) env('SEED_ADMIN_PASSWORD', '');
            if ($password === '') {
                $password = Str::password(20);
            }

            User::query()->updateOrCreate(
                ['email' => 'admin@horilla.test'],
                [
                    'name' => 'Concept Admin',
                    'password' => Hash::make($password),
                    'access_level' => 'super_admin',
                ]
            );
        }
    }
}
