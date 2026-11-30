<?php

use App\Enums\WaitlistStatus;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Models\WaitlistEntry;
use App\Services\SettingsService;
use Carbon\Carbon;
use Database\Seeders\ScheduleSeeder;
use Livewire\Livewire;

beforeEach(function () {
    Carbon::setTestNow('2026-12-01 08:00'); // martes
    $this->seed(ScheduleSeeder::class);      // lunes a sábado 9-13 y 14-19
    $this->barber = Barber::factory()->create();
    $this->corte = Service::factory()->create(['name' => 'Corte normal', 'duration_minutes' => 20, 'price' => 20000]);
    $this->barba = Service::factory()->create(['name' => 'Barba', 'duration_minutes' => 10, 'price' => 10000]);
});

afterEach(fn () => Carbon::setTestNow());

it('muestra la pantalla pública sin iniciar sesión', function () {
    $this->get('/')->assertOk()->assertSee('Reserva tu turno')->assertSee('Corte normal')->assertDontSee('Inactivo');
});

it('no ofrece servicios inactivos', function () {
    Service::factory()->inactive()->create(['name' => 'Servicio oculto']);
    $this->get('/')->assertDontSee('Servicio oculto');
});

it('suma duración y precio de los servicios elegidos', function () {
    Livewire::test('pages::booking')
        ->call('toggleService', $this->corte->id)->call('toggleService', $this->barba->id)
        ->assertSet('serviceIds', [$this->corte->id, $this->barba->id])
        ->assertSeeInOrder(['Total', '30 min', '$30.000'])
        ->call('toggleService', $this->barba->id)
        ->assertSee('20 min');
});

it('ofrece solo días abiertos (sin domingos) y marca los que no tienen horas', function () {
    $component = Livewire::test('pages::booking')->call('toggleService', $this->corte->id);
    $days = collect($component->get('days'));

    expect($days->pluck('date'))->not->toContain('2026-12-06')   // domingo
        ->and($days->pluck('date'))->toContain('2026-12-02')
        ->and($days->firstWhere('date', '2026-12-02')['hasSlots'])->toBeTrue()
        ->and($days->firstWhere('date', '2026-12-15')['hasSlots'])->toBeFalse(); // pasa la anticipación máxima (14 días desde las 8:00)
});

it('completa una reserva y redirige a la confirmación firmada', function () {
    $component = Livewire::test('pages::booking')
        ->call('toggleService', $this->corte->id)
        ->call('selectDate', '2026-12-02')
        ->call('selectTime', '10:00')
        ->set('name', 'Juan Pérez')->set('phone', '300 123 4567')
        ->call('reserve')
        ->assertHasNoErrors();

    $appointment = Appointment::firstOrFail();
    expect($appointment->starts_at->format('Y-m-d H:i'))->toBe('2026-12-02 10:00')
        ->and($appointment->customer->phone)->toBe('3001234567')
        ->and($appointment->origin->value)->toBe('web');

    $url = $component->effects['redirect'];
    expect($url)->toContain('/reserva/'.$appointment->id)->toContain('signature=');
    $this->get($url)->assertOk()->assertSee('Turno confirmado');
});

it('manda el mensaje de confirmación con el enlace firmado por el driver log', function () {
    Livewire::test('pages::booking')
        ->call('toggleService', $this->corte->id)->call('selectDate', '2026-12-02')->call('selectTime', '10:00')
        ->set('name', 'Juan')->set('phone', '3001234567')->call('reserve');

    $log = NotificationLog::firstOrFail();
    expect($log->type)->toBe('cita_confirmada')->and($log->channel)->toBe('log')
        ->and($log->recipient)->toBe('3001234567')->and($log->status)->toBe('enviado')
        ->and($log->message)->toContain('Juan')->toContain('Corte normal')->toContain('/reserva/')->toContain('signature=');
});

it('valida nombre y celular', function () {
    Livewire::test('pages::booking')
        ->call('toggleService', $this->corte->id)->call('selectDate', '2026-12-02')->call('selectTime', '10:00')
        ->set('name', '')->set('phone', '12345')
        ->call('reserve')
        ->assertHasErrors(['name', 'phone']);
    expect(Appointment::count())->toBe(0);
});

it('rechaza una segunda cita activa con el mismo teléfono', function () {
    $book = fn (string $time) => Livewire::test('pages::booking')
        ->call('toggleService', $this->corte->id)->call('selectDate', '2026-12-02')->call('selectTime', $time)
        ->set('name', 'Juan')->set('phone', '3001234567')->call('reserve');

    $book('10:00');
    $book('15:00')->assertHasErrors(['phone']);
    expect(Appointment::count())->toBe(1);
});

it('permite más citas por teléfono si la regla lo permite', function () {
    app(SettingsService::class)->update(['citas_activas_por_telefono' => 2]);
    foreach (['10:00', '15:00'] as $time) {
        Livewire::test('pages::booking')
            ->call('toggleService', $this->corte->id)->call('selectDate', '2026-12-02')->call('selectTime', $time)
            ->set('name', 'Juan')->set('phone', '3001234567')->call('reserve')->assertHasNoErrors();
    }
    expect(Appointment::count())->toBe(2);
});

it('si la hora se ocupó mientras el cliente decidía, muestra el error y pide otra', function () {
    $component = Livewire::test('pages::booking')
        ->call('toggleService', $this->corte->id)->call('selectDate', '2026-12-02')->call('selectTime', '10:00');

    Appointment::factory()->at('2026-12-02 10:00')->create(['barber_id' => $this->barber->id]);

    $component->set('name', 'Ana')->set('phone', '3110000000')->call('reserve')
        ->assertHasErrors(['time'])->assertSet('time', null);
    expect(Appointment::count())->toBe(1);
});

it('ofrece la lista de espera cuando el día no tiene horas', function () {
    // 2026-12-02 completo: una cita larga de 09:00 a 13:00 y otra de 14:00 a 19:00
    Appointment::factory()->at('2026-12-02 09:00', 235)->create(['barber_id' => $this->barber->id]);
    Appointment::factory()->at('2026-12-02 14:00', 295)->create(['barber_id' => $this->barber->id]);

    Livewire::test('pages::booking')
        ->call('toggleService', $this->corte->id)->call('selectDate', '2026-12-02')
        ->assertSee('Ese día no tiene horas disponibles')
        ->set('name', 'Luis')->set('phone', '3120000000')->set('slotPref', 'tarde')
        ->call('joinWaitlist')->assertHasNoErrors()->assertSee('quedaste en la lista de espera');

    $entry = WaitlistEntry::firstOrFail();
    expect($entry->date->toDateString())->toBe('2026-12-02')->and($entry->slot->value)->toBe('tarde')
        ->and($entry->status)->toBe(WaitlistStatus::Waiting)->and($entry->service_ids)->toBe([$this->corte->id])
        ->and($entry->duration_minutes)->toBe(20);

    Livewire::test('pages::booking')
        ->call('toggleService', $this->corte->id)->call('selectDate', '2026-12-02')
        ->set('name', 'Luis')->set('phone', '3120000000')->call('joinWaitlist')
        ->assertHasErrors(['phone']); // ya inscrito
    expect(WaitlistEntry::count())->toBe(1);
});

it('no deja inscribirse en lista de espera un día que sí tiene horas', function () {
    Livewire::test('pages::booking')
        ->call('toggleService', $this->corte->id)->call('selectDate', '2026-12-02')
        ->set('name', 'Luis')->set('phone', '3120000000')->call('joinWaitlist')
        ->assertHasErrors(['phone']);
    expect(WaitlistEntry::count())->toBe(0);
});
