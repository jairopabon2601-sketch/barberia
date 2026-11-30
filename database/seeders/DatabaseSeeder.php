<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use App\Services\BarberManager;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::updateOrCreate(
            ['email' => env('ADMIN_EMAIL', 'admin@barberia.test')],
            [
                'name' => env('ADMIN_NAME', 'Administrador'),
                'password' => env('ADMIN_PASSWORD', 'cambiar-esta-clave'),
                'role' => Role::Admin,
                'is_active' => true,
                'email_verified_at' => now(),
            ],
        );

        app(BarberManager::class)->ensureForUser($admin);

        $this->call([ServiceSeeder::class, ScheduleSeeder::class]);
    }
}
