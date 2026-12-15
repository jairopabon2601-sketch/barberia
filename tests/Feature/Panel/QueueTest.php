<?php

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Services\AppointmentManager;
use App\Services\AttendanceService;
use App\Services\QueueService;
use App\Services\ScheduleService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

// Miércoles 2026-12-02. Horario 09:00-13:00 y 14:00-19:00. Limpieza 5 min.
beforeEach(function () {
    Carbon::setTestNow('2026-12-02 10:00');
    app(ScheduleService::class)->saveWeek(null, [3 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']]]);
    $this->barber = Barber::factory()->create();
    $this->corte = Service::factory()->create(['name' => 'Corte', 'duration_minutes' => 20, 'price' => 20000]);
    $this->cejas = Service::factory()->create(['name' => 'Cejas', 'duration_minutes' => 10, 'price' => 5000]);
    $this->queue = app(QueueService::class);
    $this->now = CarbonImmutable::parse('2026-12-02 10:00');
    $this->join = fn (?array $services = null, ?Barber $b = null, string $name = 'Pedro', ?string $phone = null, ?CarbonImmutable $now = null) => $this->queue->join(['name' => $name, 'phone' => $phone], $services ?? [$this->corte->id], $b, $now ?? $this->now);
    $this->times = fn (Barber $b) => $this->queue->entries($b, $this->now)->map(fn ($e) => $e['start']->format('H:i').'-'.$e['end']->format('H:i'))->all();
});

afterEach(fn () => Carbon::setTestNow());

it('anota a alguien sin teléfono con hora estimada ahora mismo', function () {
    $entry = ($this->join)();
    expect($entry->status)->toBe(AppointmentStatus::Queued)->and($entry->type->value)->toBe('fila')->and($entry->origin->value)->toBe('local')
        ->and($entry->services)->toHaveCount(1)->and($entry->customer->phone)->toBeNull()
        ->and(($this->times)($this->barber))->toBe(['10:00-10:20'])
        ->and(NotificationLog::count())->toBe(0);
});

it('calcula puesto y hora estimada contando la limpieza', function () {
    ($this->join)();
    ($this->join)([$this->corte->id, $this->cejas->id]);
    $entries = $this->queue->entries($this->barber, $this->now);

    expect($entries->pluck('position')->all())->toBe([1, 2])
        ->and(($this->times)($this->barber))->toBe(['10:00-10:20', '10:25-10:55']);
});

it('la fila cede ante las citas: espera a que termine la cita si no cabe antes', function () {
    Appointment::factory()->at('2026-12-02 10:20')->create(['barber_id' => $this->barber->id]); // bloque 10:20-10:45
    ($this->join)([$this->corte->id, $this->cejas->id]); // 30 min + 5 = 35 → no cabe antes de las 10:20
    expect(($this->times)($this->barber))->toBe(['10:45-11:15']);
});

it('un servicio corto cabe antes de la próxima cita', function () {
    Appointment::factory()->at('2026-12-02 10:20')->create(['barber_id' => $this->barber->id]);
    ($this->join)([$this->cejas->id]); // 10 + 5 = 15 → termina 10:15 <= 10:20
    expect(($this->times)($this->barber))->toBe(['10:00-10:10']);
});

it('no cruza la pausa de almuerzo', function () {
    $now = CarbonImmutable::parse('2026-12-02 12:50');
    $this->queue->join(['name' => 'A'], [$this->corte->id], $this->barber, $now); // 12:50 + 25 = 13:15 > 13:00
    expect($this->queue->entries($this->barber, $now)->first()['start']->format('H:i'))->toBe('14:00');
});

it('rechaza anotar a quien ya no alcanza a atenderse hoy', function () {
    $now = CarbonImmutable::parse('2026-12-02 18:50');
    $this->queue->join(['name' => 'A'], [$this->corte->id], $this->barber, $now);
})->throws(BookingRuleException::class, 'No alcanza');

it('asigna al primero libre, el que lo atendería antes', function () {
    $second = Barber::factory()->create();
    ($this->join)([$this->corte->id], $this->barber); // el 1 queda ocupado hasta 10:25
    $b = ($this->join)([$this->corte->id], null, 'Luis');
    expect($b->barber_id)->toBe($second->id);
});

it('en empate asigna al barbero de menor id', function () {
    Barber::factory()->create();
    $entry = ($this->join)();
    expect($entry->barber_id)->toBe($this->barber->id);
});

it('permite elegir un barbero concreto', function () {
    Barber::factory()->create();
    $second = Barber::factory()->create();
    expect(($this->join)([$this->corte->id], $second)->barber_id)->toBe($second->id);
});

it('ignora barberos inactivos', function () {
    $this->barber->update(['is_active' => false]);
    ($this->join)();
})->throws(BookingRuleException::class);

it('respeta contingencias activas al estimar', function () {
    Contingency::create(['barber_id' => $this->barber->id, 'type' => 'pausa', 'starts_at' => '2026-12-02 10:00', 'ends_at' => '2026-12-02 10:30']);
    ($this->join)();
    expect(($this->times)($this->barber))->toBe(['10:30-10:50']);
});

it('avisa por mensaje al anotar si dejó teléfono', function () {
    ($this->join)(null, null, 'Pedro', '300 123 4567');
    $log = NotificationLog::firstOrFail();
    expect($log->type)->toBe('fila_anotado')->and($log->recipient)->toBe('3001234567')->and($log->message)->toContain('Puesto 1')->toContain('10:00 am');
});

it('notifyUpcoming envía cuando faltan 10 min o menos y no repite', function () {
    $barber = $this->barber;
    $primero = ($this->join)(null, null, 'Primero', null);
    ($this->join)(null, null, 'Segundo', '3001234567');
    app(AttendanceService::class)->start($primero, $this->now); // en atención 10:00-10:20 → el segundo, 10:25
    NotificationLog::query()->delete();

    $at = fn (string $t) => CarbonImmutable::parse("2026-12-02 $t");
    expect($this->queue->notifyUpcoming($at('10:00')))->toBe(0)     // faltan 25
        ->and($this->queue->notifyUpcoming($at('10:15')))->toBe(1)  // turno estimado 10:25 → faltan 10
        ->and($this->queue->notifyUpcoming($at('10:16')))->toBe(0); // ya se avisó
    expect(NotificationLog::where('type', 'fila_turno_cerca')->count())->toBe(1);
});

it('liberar a alguien de la fila adelanta a los demás', function () {
    $a = ($this->join)(null, null, 'A');
    ($this->join)(null, null, 'B');
    expect(($this->times)($this->barber))->toBe(['10:00-10:20', '10:25-10:45']);

    app(AppointmentManager::class)->cancelByBarber($a);
    expect(($this->times)($this->barber))->toBe(['10:00-10:20']);
});

// Revisión, falla 3: la fila de días anteriores nunca se cerraba.
it('la fila de ayer no aparece hoy, no recibe avisos y se cierra de noche', function () {
    $customer = Customer::factory()->create(['name' => 'Ayer', 'phone' => '3001234567']);
    $ayer = Appointment::factory()->at('2026-12-01 18:00')->create([
        'barber_id' => $this->barber->id, 'customer_id' => $customer->id,
        'type' => AppointmentType::Queue, 'origin' => AppointmentOrigin::Local, 'status' => AppointmentStatus::Queued,
    ]);
    $hoy = ($this->join)();

    expect($this->queue->entries($this->barber, $this->now)->pluck('appointment.id')->all())->toBe([$hoy->id])
        ->and(($this->times)($this->barber))->toBe(['10:00-10:20'])
        ->and(app(AttendanceService::class)->next($this->barber, $this->now)['appointment']?->id)->toBe($hoy->id)
        ->and($this->queue->notifyUpcoming($this->now))->toBe(0);

    expect($this->queue->closePastDays($this->now))->toBe(1)
        ->and($ayer->fresh()->status)->toBe(AppointmentStatus::Canceled)
        ->and($ayer->fresh()->canceled_by)->toBe('sistema')
        ->and($hoy->fresh()->status)->toBe(AppointmentStatus::Queued);
});
