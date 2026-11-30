<?php

use App\Models\Barber;
use App\Models\Service;
use App\Models\User;
use App\Services\ScheduleService;
use App\Services\SettingsService;
use Database\Seeders\ScheduleSeeder;
use Database\Seeders\ServiceSeeder;
use Livewire\Livewire;

beforeEach(fn () => $this->actingAs(User::factory()->admin()->create()));

it('solo el administrador accede a la configuración', function (string $route) {
    $this->get(route($route))->assertOk();

    auth()->logout();
    $this->actingAs(User::factory()->create())->get(route($route))->assertForbidden();
})->with(['admin.services', 'admin.barbers', 'admin.schedules', 'admin.rules']);

it('siembra los cuatro servicios iniciales', function () {
    $this->seed(ServiceSeeder::class);
    expect(Service::orderBy('id')->pluck('duration_minutes', 'name')->all())->toBe([
        'Corte normal' => 20, 'Barba' => 10, 'Cejas' => 10, 'Corte con diseño' => 40,
    ]);
});

it('crea y edita un servicio', function () {
    Livewire::test('pages::admin.services')
        ->set('name', 'Afeitado')->set('duration_minutes', 15)->set('price', 12000)
        ->call('save')->assertHasNoErrors();
    $service = Service::where('name', 'Afeitado')->firstOrFail();
    expect($service->price)->toBe(12000)->and($service->is_active)->toBeTrue();

    Livewire::test('pages::admin.services')->call('edit', $service->id)
        ->set('price', 15000)->call('save');
    expect($service->fresh()->price)->toBe(15000);
});

it('valida servicios', function () {
    Service::factory()->create(['name' => 'Barba']);
    Livewire::test('pages::admin.services')
        ->set('name', 'Barba')->set('duration_minutes', 2)->set('price', -1)
        ->call('save')->assertHasErrors(['name', 'duration_minutes', 'price']);
});

it('activa y desactiva un servicio', function () {
    $service = Service::factory()->create();
    Livewire::test('pages::admin.services')->call('toggle', $service->id);
    expect($service->fresh()->is_active)->toBeFalse();
});

it('crea un barbero con su usuario de acceso', function () {
    Livewire::test('pages::admin.barbers')
        ->set('name', 'Carlos')->set('email', 'carlos@barberia.test')->set('password', 'clave-segura-1')
        ->call('save')->assertHasNoErrors();

    $barber = Barber::where('name', 'Carlos')->firstOrFail();
    expect($barber->user->email)->toBe('carlos@barberia.test')
        ->and($barber->user->isBarber())->toBeTrue()
        ->and($barber->user->is_active)->toBeTrue();
});

it('desactivar un barbero desactiva su acceso', function () {
    $user = User::factory()->create();
    $barber = Barber::factory()->create(['user_id' => $user->id]);
    Livewire::test('pages::admin.barbers')->call('toggle', $barber->id);
    expect($barber->fresh()->is_active)->toBeFalse()->and($user->fresh()->is_active)->toBeFalse();
});

it('guarda el horario general desde la pantalla', function () {
    $this->seed(ScheduleSeeder::class);
    Livewire::test('pages::admin.schedules')
        ->call('removeRange', 1, 1)
        ->set('week.1.0.end', '12:00')
        ->call('save')->assertHasNoErrors();

    $ranges = app(ScheduleService::class)->week(null)[1];
    expect($ranges)->toBe([['start' => '09:00', 'end' => '12:00']]);
});

it('muestra errores de horario inválido', function () {
    $this->seed(ScheduleSeeder::class);
    Livewire::test('pages::admin.schedules')
        ->set('week.1.0.end', '08:00')
        ->call('save')->assertHasErrors(['week.1.0.end']);
});

it('personaliza el horario de un barbero', function () {
    $this->seed(ScheduleSeeder::class);
    $barber = Barber::factory()->create();
    Livewire::test('pages::admin.schedules')
        ->set('target', (string) $barber->id)
        ->call('customize');
    expect($barber->fresh()->hasOwnSchedule())->toBeTrue();
});

it('guarda y restaura las reglas', function () {
    Livewire::test('pages::admin.rules')
        ->set('values.hueco_libre_minimo', 25)->set('values.apertura_automatica_huecos', null)
        ->call('save')->assertHasNoErrors();
    expect(app(SettingsService::class)->get('hueco_libre_minimo'))->toBe(25);

    Livewire::test('pages::admin.rules')->call('restore');
    expect(app(SettingsService::class)->get('hueco_libre_minimo'))->toBe(20);
});

it('valida las reglas', function () {
    Livewire::test('pages::admin.rules')
        ->set('values.intervalo_horarios', 1)->set('values.avisos_por_cupo', '')
        ->call('save')->assertHasErrors(['values.intervalo_horarios', 'values.avisos_por_cupo']);
});
