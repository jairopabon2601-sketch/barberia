<?php

use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\GapOpening;
use App\Models\Service;
use App\Services\AppointmentBooker;
use App\Services\Availability\AvailabilityService;
use App\Services\GapService;
use App\Services\ScheduleService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

beforeEach(function () {
    Carbon::setTestNow('2026-12-02 09:00');
    app(ScheduleService::class)->saveWeek(null, [3 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '19:00']]]);
    $this->barber = Barber::factory()->create();
    Service::factory()->create(['duration_minutes' => 10]); // mínimo útil = 10 + 5 limpieza = 15
    $this->gaps = app(GapService::class);
    $this->at = fn (string $t) => CarbonImmutable::parse("2026-12-02 $t");
    $this->cita = fn (string $t, int $min = 20) => Appointment::factory()->at("2026-12-02 $t", $min)->create(['barber_id' => $this->barber->id]);
    $this->list = fn (string $now = '09:00') => collect($this->gaps->freeIntervals($this->barber, ($this->at)($now)))
        ->map(fn ($g) => $g['start']->format('H:i').'-'.$g['end']->format('H:i'))->all();
});

afterEach(fn () => Carbon::setTestNow());

it('lista solo los huecos acotados por una cita, no el resto libre del día', function () {
    ($this->cita)('10:00'); // bloque 10:00-10:25
    ($this->cita)('11:00');
    expect(($this->list)())->toBe(['09:00-10:00', '10:25-11:00']); // después de 11:25 no hay otra cita: no es hueco
});

it('recorta el hueco a partir de ahora', function () {
    ($this->cita)('10:00');
    expect(($this->list)('09:30'))->toBe(['09:30-10:00']);
});

it('descarta huecos más cortos que el servicio más corto con limpieza', function () {
    ($this->cita)('10:00');
    ($this->cita)('10:35'); // hueco 10:25-10:35 = 10 min < 15
    expect(($this->list)())->toBe(['09:00-10:00']);
});

it('una contingencia también acota un hueco', function () {
    Contingency::create(['barber_id' => $this->barber->id, 'type' => 'pausa', 'starts_at' => '2026-12-02 10:00', 'ends_at' => '2026-12-02 10:30']);
    expect(($this->list)())->toBe(['09:00-10:00']);
});

it('abre un hueco y el motor deja llenarlo por completo', function () {
    ($this->cita)('09:00');   // bloque 09:00-09:25
    ($this->cita)('10:00');
    $av = app(AvailabilityService::class);
    $now = ($this->at)('08:00');
    // 30 min + 5 limpieza = 35 → ocupa exactamente 09:25-10:00
    expect($av->isSlotValid($this->barber, ($this->at)('09:25'), 30, $now))->toBeFalse();

    $this->gaps->open($this->barber, ($this->at)('09:25'), ($this->at)('10:00'), now: ($this->at)('08:00'));
    expect($av->isSlotValid($this->barber, ($this->at)('09:25'), 30, $now))->toBeTrue();
});

it('no abre huecos que se cruzan con citas, ni el tramo final libre, ni duplicados', function () {
    ($this->cita)('10:00');
    ($this->cita)('11:00');
    $now = ($this->at)('09:00');

    expect(fn () => $this->gaps->open($this->barber, ($this->at)('09:30'), ($this->at)('10:30'), now: $now))->toThrow(BookingRuleException::class);
    expect(fn () => $this->gaps->open($this->barber, ($this->at)('11:25'), ($this->at)('13:00'), now: $now))->toThrow(BookingRuleException::class);

    $this->gaps->open($this->barber, ($this->at)('10:25'), ($this->at)('11:00'), now: $now);
    expect(fn () => $this->gaps->open($this->barber, ($this->at)('10:25'), ($this->at)('11:00'), now: $now))->toThrow(BookingRuleException::class, 'ya está abierto');
});

it('el listado marca el hueco ya abierto', function () {
    ($this->cita)('10:00');
    ($this->cita)('11:00');
    $this->gaps->open($this->barber, ($this->at)('10:25'), ($this->at)('11:00'), now: ($this->at)('09:00'));
    $g = collect($this->gaps->freeIntervals($this->barber, ($this->at)('09:00')));
    expect($g->firstWhere(fn ($x) => $x['start']->format('H:i') === '10:25')['opening'])->not->toBeNull()
        ->and($g->firstWhere(fn ($x) => $x['start']->format('H:i') === '09:00')['opening'])->toBeNull();
});

it('permite cerrar un hueco que nadie reservó y el motor deja de eximirlo', function () {
    ($this->cita)('09:00');
    ($this->cita)('10:00');
    $now = ($this->at)('08:00');
    $opening = $this->gaps->open($this->barber, ($this->at)('09:25'), ($this->at)('10:00'), now: $now);

    $this->gaps->close($opening, $now);
    expect($opening->fresh()->closed_at)->not->toBeNull()
        ->and(app(AvailabilityService::class)->isSlotValid($this->barber, ($this->at)('09:25'), 30, $now))->toBeFalse();
});

it('no deja cerrar un hueco que ya se reservó', function () {
    ($this->cita)('09:00');
    ($this->cita)('10:00');
    $now = ($this->at)('08:00');
    $opening = $this->gaps->open($this->barber, ($this->at)('09:25'), ($this->at)('10:00'), now: $now);

    app(AppointmentBooker::class)->book(['name' => 'Ana', 'phone' => '3110000000'], [Service::first()->id], ($this->at)('09:25'), now: $now);

    expect($this->gaps->isBooked($opening))->toBeTrue();
    expect(fn () => $this->gaps->close($opening, $now))->toThrow(BookingRuleException::class, 'reserva');
    expect($opening->fresh()->closed_at)->toBeNull();
});

describe('apertura automática', function () {
    beforeEach(function () {
        ($this->cita)('10:00');
        ($this->cita)('12:00'); // huecos: 09:00-10:00 (ahora), 10:25-12:00
    });

    it('no hace nada si está desactivada (por defecto)', function () {
        expect($this->gaps->autoOpen(($this->at)('09:00')))->toBe(0)->and(GapOpening::count())->toBe(0);
    });

    it('abre los huecos que empiezan dentro de los próximos X minutos', function () {
        app(SettingsService::class)->update(['apertura_automatica_huecos' => 30]);
        expect($this->gaps->autoOpen(($this->at)('09:00')))->toBe(1); // 09:00-10:00 empieza ya; 10:25 está a 85 min
        $o = GapOpening::firstOrFail();
        expect($o->is_automatic)->toBeTrue()->and($o->starts_at->format('H:i'))->toBe('09:00');

        expect($this->gaps->autoOpen(($this->at)('09:00')))->toBe(0); // idempotente

        expect($this->gaps->autoOpen(($this->at)('10:00')))->toBe(1); // ya llega el de 10:25 (a 25 min)
        expect(GapOpening::count())->toBe(2);
    });
});
