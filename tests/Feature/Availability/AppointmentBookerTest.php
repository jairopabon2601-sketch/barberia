<?php

use App\Exceptions\SlotUnavailableException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\Service;
use App\Services\AppointmentBooker;
use App\Services\ScheduleService;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    app(ScheduleService::class)->saveWeek(null, [
        1 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '18:00']],
    ]);
    $this->barber = Barber::factory()->create();
    $this->corte = Service::factory()->create(['name' => 'Corte normal', 'duration_minutes' => 20, 'price' => 20000]);
    $this->barba = Service::factory()->create(['name' => 'Barba', 'duration_minutes' => 10, 'price' => 10000]);
    $this->now = CarbonImmutable::parse('2026-12-01 08:00');
    $this->at = fn (string $t) => CarbonImmutable::parse('2026-12-07 '.$t);
    $this->booker = app(AppointmentBooker::class);
    $this->customer = ['name' => 'Juan Pérez', 'phone' => '300 123 4567'];
});

it('crea la cita sumando la duración de varios servicios y copia duración y precio', function () {
    $a = $this->booker->book($this->customer, [$this->corte->id, $this->barba->id], ($this->at)('10:00'), now: $this->now);

    expect($a->starts_at->format('H:i'))->toBe('10:00')
        ->and($a->ends_at->format('H:i'))->toBe('10:30')
        ->and($a->status->value)->toBe('agendado')->and($a->type->value)->toBe('cita')
        ->and($a->barber_id)->toBe($this->barber->id)
        ->and($a->services)->toHaveCount(2);

    $this->corte->update(['price' => 99999, 'duration_minutes' => 99]);
    expect($a->fresh()->services->firstWhere('name', 'Corte normal')->price)->toBe(20000)
        ->and($a->fresh()->services->firstWhere('name', 'Corte normal')->duration_minutes)->toBe(20);
});

it('reutiliza al cliente por teléfono normalizado', function () {
    app(SettingsService::class)->update(['citas_activas_por_telefono' => 2]);
    $this->booker->book($this->customer, [$this->corte->id], ($this->at)('09:00'), now: $this->now);
    $this->booker->book(['name' => 'Juan P.', 'phone' => '+57 300-123-4567'], [$this->corte->id], ($this->at)('15:00'), now: $this->now);

    expect(Customer::count())->toBe(1)->and(Customer::first()->phone)->toBe('3001234567')->and(Customer::first()->name)->toBe('Juan P.');
});

it('rechaza reservar la misma hora dos veces', function () {
    $this->booker->book($this->customer, [$this->corte->id], ($this->at)('10:00'), now: $this->now);

    expect(fn () => $this->booker->book(['name' => 'Ana', 'phone' => '3110000000'], [$this->corte->id], ($this->at)('10:00'), now: $this->now))
        ->toThrow(SlotUnavailableException::class);
    expect(Appointment::count())->toBe(1)->and(Customer::count())->toBe(1);
});

it('rechaza una hora que rompe el hueco libre mínimo', function () {
    $this->booker->book($this->customer, [$this->corte->id], ($this->at)('10:00'), now: $this->now);

    expect(fn () => $this->booker->book(['name' => 'Ana', 'phone' => '3110000000'], [$this->corte->id], ($this->at)('10:30'), now: $this->now))
        ->toThrow(SlotUnavailableException::class);
});

it('con dos barberos asigna al segundo cuando el primero está ocupado', function () {
    $second = Barber::factory()->create();
    $a = $this->booker->book($this->customer, [$this->corte->id], ($this->at)('10:00'), now: $this->now);
    $b = $this->booker->book(['name' => 'Ana', 'phone' => '3110000000'], [$this->corte->id], ($this->at)('10:00'), now: $this->now);

    expect($a->barber_id)->toBe($this->barber->id)->and($b->barber_id)->toBe($second->id);
    expect(fn () => $this->booker->book(['name' => 'Luis', 'phone' => '3120000000'], [$this->corte->id], ($this->at)('10:00'), now: $this->now))
        ->toThrow(SlotUnavailableException::class);
});

it('permite pedir un barbero concreto y valida su hueco', function () {
    $second = Barber::factory()->create();
    $this->booker->book($this->customer, [$this->corte->id], ($this->at)('10:00'), barber: $second, now: $this->now);

    expect(fn () => $this->booker->book(['name' => 'Ana', 'phone' => '3110000000'], [$this->corte->id], ($this->at)('10:00'), barber: $second, now: $this->now))
        ->toThrow(SlotUnavailableException::class);
});

it('rechaza servicios inactivos o inexistentes', function () {
    $this->corte->update(['is_active' => false]);
    expect(fn () => $this->booker->book($this->customer, [$this->corte->id], ($this->at)('10:00'), now: $this->now))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $this->booker->book($this->customer, [9999], ($this->at)('10:00'), now: $this->now))
        ->toThrow(InvalidArgumentException::class);
});

it('rechaza horas fuera de la ventana de reserva', function () {
    expect(fn () => $this->booker->book($this->customer, [$this->corte->id], ($this->at)('10:00'), now: CarbonImmutable::parse('2026-12-07 09:30')))
        ->toThrow(SlotUnavailableException::class); // menos de 1 hora de anticipación
});

it('bloquea filas con FOR UPDATE antes de validar para serializar reservas simultáneas', function () {
    $queries = [];
    DB::listen(function ($q) use (&$queries) {
        $queries[] = strtolower($q->sql);
    });

    $this->booker->book($this->customer, [$this->corte->id], ($this->at)('10:00'), now: $this->now);

    $locks = collect($queries)->filter(fn ($q) => str_contains($q, 'for update'));
    $firstInsert = collect($queries)->search(fn ($q) => str_starts_with($q, 'insert into `appointments`'));
    $firstLock = collect($queries)->search(fn ($q) => str_contains($q, 'for update'));

    expect($locks->count())->toBeGreaterThanOrEqual(2)           // barberos + citas
        ->and(collect($queries)->first(fn ($q) => str_contains($q, 'for update')))->toContain('from `barbers`')
        ->and($firstLock)->toBeLessThan($firstInsert);
});

it('no deja datos a medias si la reserva falla dentro de la transacción', function () {
    $this->booker->book($this->customer, [$this->corte->id], ($this->at)('10:00'), now: $this->now);
    try {
        $this->booker->book(['name' => 'Ana', 'phone' => '3110000000'], [$this->corte->id], ($this->at)('10:00'), now: $this->now);
    } catch (SlotUnavailableException) {
    }
    expect(Customer::where('phone', '3110000000')->exists())->toBeFalse();
});
