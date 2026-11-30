<?php

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Services\ReminderService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;

// Cita el 2026-12-02 a las 10:00. Recordatorio por defecto: 120 min antes.
beforeEach(function () {
    Carbon::setTestNow('2026-12-01 08:00');
    $this->barber = Barber::factory()->create();
    $this->svc = app(ReminderService::class);
    $this->cita = function (string $start = '2026-12-02 10:00', ?string $phone = 'auto', ?string $createdAt = '2026-12-01 08:00') {
        $phone = $phone === 'auto' ? '3'.fake()->unique()->numerify('#########') : $phone;
        $a = Appointment::factory()->at($start)->create([
            'barber_id' => $this->barber->id,
            'customer_id' => Customer::factory()->create(['name' => 'Ana', 'phone' => $phone])->id,
        ]);
        $a->services()->create(['service_id' => Service::factory()->create(['name' => 'Corte'])->id, 'name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
        $a->forceFill(['created_at' => $createdAt])->save();

        return $a;
    };
    $this->at = fn (string $t) => CarbonImmutable::parse("2026-12-02 $t");
});

afterEach(fn () => Carbon::setTestNow());

it('no envía antes de que falten 2 horas', function () {
    ($this->cita)();
    expect($this->svc->sendDue(($this->at)('07:59')))->toBe(0);
});

it('envía cuando faltan 2 horas, con enlace para cancelar o cambiar', function () {
    $a = ($this->cita)();
    expect($this->svc->sendDue(($this->at)('08:00')))->toBe(1);

    $log = NotificationLog::where('type', 'cita_recordatorio')->firstOrFail();
    expect($log->recipient)->toBe($a->customer->phone)->and($log->appointment_id)->toBe($a->id)
        ->and($log->message)->toContain('Ana')->toContain('Corte')->toContain('10:00 a. m.')->toContain('/reserva/'.$a->id)->toContain('signature=');
});

it('envía una sola vez por cita', function () {
    ($this->cita)();
    expect($this->svc->sendDue(($this->at)('08:00')))->toBe(1)
        ->and($this->svc->sendDue(($this->at)('08:01')))->toBe(0)
        ->and($this->svc->sendDue(($this->at)('09:30')))->toBe(0);
});

it('no envía si la cita ya empezó', function () {
    ($this->cita)();
    expect($this->svc->sendDue(($this->at)('10:01')))->toBe(0);
});

it('no recuerda citas reservadas con menos antelación que el recordatorio', function () {
    ($this->cita)('2026-12-02 10:00', 'auto', '2026-12-02 08:30'); // reservada 1.5 h antes
    expect($this->svc->sendDue(($this->at)('08:31')))->toBe(0);
});

it('omite clientes sin teléfono, citas canceladas, pospuestas y de la fila', function () {
    ($this->cita)('2026-12-02 10:00', null);
    ($this->cita)('2026-12-02 10:10')->update(['status' => AppointmentStatus::Canceled]);
    ($this->cita)('2026-12-02 10:20')->update(['status' => AppointmentStatus::Postponed]);
    ($this->cita)('2026-12-02 10:30')->update(['type' => 'fila', 'status' => AppointmentStatus::Queued]);
    expect($this->svc->sendDue(($this->at)('08:30')))->toBe(0);
});

it('el tiempo es parametrizable y se puede desactivar', function () {
    ($this->cita)();
    app(SettingsService::class)->update(['recordatorio_antes' => 60]);
    expect($this->svc->sendDue(($this->at)('08:30')))->toBe(0)->and($this->svc->sendDue(($this->at)('09:00')))->toBe(1);

    NotificationLog::query()->delete();
    app(SettingsService::class)->update(['recordatorio_antes' => '']);
    expect($this->svc->sendDue(($this->at)('09:30')))->toBe(0);
});

it('el comando está programado cada minuto y funciona', function () {
    $this->artisan('citas:recordatorios')->assertSuccessful();
    $events = collect(app(Schedule::class)->events());
    expect($events->contains(fn ($e) => str_contains($e->command, 'citas:recordatorios') && $e->expression === '* * * * *'))->toBeTrue();
});
