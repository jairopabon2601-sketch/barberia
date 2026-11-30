<?php

use App\Enums\Role;
use App\Models\Barber;
use App\Models\Schedule;
use App\Models\Service;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;

it('crea el administrador con su perfil de barbero, los servicios y el horario general', function () {
    $this->seed(DatabaseSeeder::class);

    $admin = User::where('email', config('barberia.admin.email'))->firstOrFail();
    expect($admin->role)->toBe(Role::Admin)->and($admin->is_active)->toBeTrue()
        ->and(Barber::where('user_id', $admin->id)->exists())->toBeTrue()
        ->and(Service::count())->toBe(4)->and(Schedule::whereNull('barber_id')->count())->toBe(12);
});

it('se puede correr varias veces sin duplicar ni cambiar la contraseña del administrador', function () {
    $this->seed(DatabaseSeeder::class);
    $admin = User::where('email', config('barberia.admin.email'))->firstOrFail();
    $admin->update(['password' => 'mi-clave-nueva-123']);

    $this->seed(DatabaseSeeder::class);

    expect(User::count())->toBe(1)->and(Barber::count())->toBe(1)->and(Service::count())->toBe(4)
        ->and(Hash::check('mi-clave-nueva-123', $admin->fresh()->password))->toBeTrue();
});

it('en producción se niega a sembrar con la contraseña por defecto o una débil', function (string $password) {
    config(['barberia.admin.password' => $password]);
    $this->app['env'] = 'production';

    app(DatabaseSeeder::class)->run();
})->with(['cambiar-esta-clave', 'corta'])->throws(RuntimeException::class, 'ADMIN_PASSWORD');

it('en producción siembra con una contraseña propia', function () {
    config(['barberia.admin.password' => 'una-clave-bien-larga-2026']);
    $this->app['env'] = 'production';

    app(DatabaseSeeder::class)->run();

    expect(User::count())->toBe(1);
});
