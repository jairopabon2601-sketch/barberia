<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\User;
use App\Services\BarberManager;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Datos mínimos para arrancar (seguro de correr en producción): administrador, servicios y horario general. */
class DatabaseSeeder extends Seeder
{
    public const DEFAULT_PASSWORD = 'cambiar-esta-clave';

    public function run(): void
    {
        $config = config('barberia.admin');

        if (app()->environment('production') && ($config['password'] === self::DEFAULT_PASSWORD || strlen((string) $config['password']) < 10)) {
            throw new RuntimeException('Define ADMIN_PASSWORD en .env con una contraseña propia (mínimo 10 caracteres) antes de sembrar en producción.');
        }

        $admin = User::firstOrCreate(
            ['email' => $config['email']],
            [
                'name' => $config['name'],
                'password' => $config['password'],
                'role' => Role::Admin,
                'is_active' => true,
                'email_verified_at' => now(),
            ],
        );

        app(BarberManager::class)->ensureForUser($admin);

        $this->call([ServiceSeeder::class, ScheduleSeeder::class]);
    }
}
