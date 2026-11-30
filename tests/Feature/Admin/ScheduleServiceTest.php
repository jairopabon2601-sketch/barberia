<?php

use App\Models\Barber;
use App\Services\ScheduleService;
use Carbon\CarbonImmutable;
use Database\Seeders\ScheduleSeeder;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->seed(ScheduleSeeder::class);
    $this->svc = app(ScheduleService::class);
    $this->monday = CarbonImmutable::parse('2026-12-07'); // lunes
    $this->sunday = CarbonImmutable::parse('2026-12-06');
});

it('devuelve los rangos del horario general con pausa de almuerzo', function () {
    $ranges = $this->svc->rangesFor(null, $this->monday);
    expect($ranges)->toHaveCount(2)
        ->and($ranges[0]['start']->format('H:i'))->toBe('09:00')
        ->and($ranges[0]['end']->format('H:i'))->toBe('13:00')
        ->and($ranges[1]['start']->format('H:i'))->toBe('14:00');
});

it('trata un día sin rangos como cerrado', function () {
    expect($this->svc->isOpen(null, $this->sunday))->toBeFalse()
        ->and($this->svc->isOpen(null, $this->monday))->toBeTrue();
});

it('un barbero sin horario propio hereda el general', function () {
    $barber = Barber::factory()->create();
    expect($this->svc->rangesFor($barber, $this->monday))->toHaveCount(2);
});

it('un barbero con horario propio ignora el general', function () {
    $barber = Barber::factory()->create();
    $this->svc->saveWeek($barber, [1 => [['start' => '10:00', 'end' => '15:00']]]);

    $ranges = $this->svc->rangesFor($barber, $this->monday);
    expect($ranges)->toHaveCount(1)->and($ranges[0]['start']->format('H:i'))->toBe('10:00')
        ->and($this->svc->isOpen($barber, CarbonImmutable::parse('2026-12-08')))->toBeFalse();
});

it('personalizar copia el general y volver a heredar lo borra', function () {
    $barber = Barber::factory()->create();
    $this->svc->customize($barber);
    expect($barber->hasOwnSchedule())->toBeTrue()
        ->and($this->svc->rangesFor($barber, $this->monday))->toHaveCount(2);

    $this->svc->inheritGeneral($barber);
    expect($barber->fresh()->hasOwnSchedule())->toBeFalse();
});

it('rechaza rangos invertidos, cruzados o con formato inválido', function (array $week) {
    $this->svc->saveWeek(null, $week);
})->with([
    'invertido' => [[1 => [['start' => '13:00', 'end' => '09:00']]]],
    'igual' => [[1 => [['start' => '09:00', 'end' => '09:00']]]],
    'cruzado' => [[1 => [['start' => '09:00', 'end' => '13:00'], ['start' => '12:00', 'end' => '15:00']]]],
    'formato' => [[1 => [['start' => '9am', 'end' => '13:00']]]],
])->throws(ValidationException::class);

it('no pierde el horario anterior si la validación falla', function () {
    try {
        $this->svc->saveWeek(null, [1 => [['start' => '13:00', 'end' => '09:00']]]);
    } catch (ValidationException) {
    }
    expect($this->svc->rangesFor(null, $this->monday))->toHaveCount(2);
});

it('permite rangos contiguos y filas vacías', function () {
    $this->svc->saveWeek(null, [1 => [['start' => '09:00', 'end' => '13:00'], ['start' => '13:00', 'end' => '18:00'], ['start' => '', 'end' => '']]]);
    expect($this->svc->rangesFor(null, $this->monday))->toHaveCount(2);
});
