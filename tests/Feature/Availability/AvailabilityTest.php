<?php

use App\Enums\AppointmentStatus;
use App\Enums\ContingencyType;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\GapOpening;
use App\Services\Availability\AvailabilityService;
use App\Services\ScheduleService;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;

// Lunes 2026-12-07, horario 09:00-13:00 y 14:00-18:00. "Ahora" = lunes anterior.
// Defaults: limpieza 5, hueco mínimo 20, intervalo 10, anticipación mínima 60 min, máxima 14 días.
const DAY = '2026-12-07';

beforeEach(function () {
    $this->barber = Barber::factory()->create();
    app(ScheduleService::class)->saveWeek(null, [
        1 => [['start' => '09:00', 'end' => '13:00'], ['start' => '14:00', 'end' => '18:00']],
    ]);
    $this->av = app(AvailabilityService::class);
    $this->now = CarbonImmutable::parse('2026-12-01 08:00');
    $this->at = fn (string $time) => CarbonImmutable::parse(DAY.' '.$time);
    $this->slots = fn (int $d = 20, ?Barber $b = null) => $this->av->slotsForBarber($b ?? $this->barber, CarbonImmutable::parse(DAY), $d, $this->now)
        ->map->format('H:i')->all();
    $this->valid = fn (string $time, int $d = 20) => $this->av->isSlotValid($this->barber, ($this->at)($time), $d, $this->now);
    $this->book = fn (string $time, int $minutes = 20, ?Barber $b = null) => Appointment::factory()->at(DAY.' '.$time, $minutes)->create(['barber_id' => ($b ?? $this->barber)->id]);
});

describe('horario de atención', function () {
    it('ofrece una cita justo al abrir', function () {
        expect(($this->slots)()[0])->toBe('09:00');
    });

    it('ofrece la última hora que aún cabe con la limpieza antes de cerrar', function () {
        // 12:30 + 20 + 5 = 12:55 <= 13:00 ; 12:40 + 25 = 13:05 > 13:00
        expect(($this->valid)('12:30'))->toBeTrue()
            ->and(($this->valid)('12:35'))->toBeTrue()
            ->and(($this->valid)('12:40'))->toBeFalse();
        expect(($this->slots)())->toContain('12:30')->not->toContain('12:40');
    });

    it('permite terminar exactamente al cierre contando la limpieza', function () {
        expect(($this->valid)('17:35'))->toBeTrue()->and(($this->valid)('17:36'))->toBeFalse();
    });

    it('rechaza horas antes de abrir y después de cerrar', function () {
        expect(($this->valid)('08:50'))->toBeFalse()->and(($this->valid)('18:00'))->toBeFalse();
    });

    it('no ofrece un servicio que no cabe en el rango', function () {
        // 40 min + 5 = 45: la última hora de la mañana es 12:10 (12:55 cierra a las 13:00)
        $slots = ($this->slots)(40);
        expect($slots)->toContain('12:10')->not->toContain('12:20');
    });

    it('un servicio no puede cruzar la pausa de almuerzo', function () {
        expect(($this->valid)('12:45'))->toBeFalse()   // terminaría 13:10
            ->and(($this->valid)('13:00'))->toBeFalse() // en pausa
            ->and(($this->valid)('13:50'))->toBeFalse()
            ->and(($this->valid)('14:00'))->toBeTrue();
        expect(($this->slots)())->not->toContain('13:00')->toContain('14:00');
    });

    it('un servicio más largo que cualquier rango nunca cabe', function () {
        expect(($this->slots)(300))->toBe([]);
    });

    it('un día cerrado no tiene horas', function () {
        $sunday = CarbonImmutable::parse('2026-12-06');
        expect($this->av->slotsForBarber($this->barber, $sunday, 20, $this->now))->toBeEmpty();
    });

    it('respeta el horario propio del barbero', function () {
        app(ScheduleService::class)->saveWeek($this->barber, [1 => [['start' => '10:00', 'end' => '11:00']]]);
        expect(($this->slots)())->toBe(['10:00', '10:10', '10:20', '10:30']);
    });
});

describe('cruces con citas y contingencias', function () {
    it('rechaza horas que se cruzan con una cita', function () {
        ($this->book)('10:00'); // ocupa 10:00-10:25 con limpieza
        expect(($this->valid)('10:00'))->toBeFalse()->and(($this->valid)('09:50'))->toBeFalse();
    });

    it('cuenta la limpieza de la cita existente', function () {
        ($this->book)('10:00');
        // hueco 20: la primera hora válida después es 10:25 + 20 = 10:45
        expect(($this->valid)('10:40'))->toBeFalse()->and(($this->valid)('10:45'))->toBeTrue();
    });

    it('rechaza horas dentro de una contingencia y las libera al terminar', function () {
        Contingency::create(['barber_id' => $this->barber->id, 'type' => ContingencyType::Pause, 'starts_at' => DAY.' 10:00', 'ends_at' => DAY.' 11:00']);
        expect(($this->valid)('10:30'))->toBeFalse()->and(($this->valid)('09:45'))->toBeFalse()->and(($this->valid)('11:00'))->toBeTrue();
    });

    it('una contingencia sin fin bloquea el resto del día', function () {
        Contingency::create(['barber_id' => $this->barber->id, 'type' => ContingencyType::CancelDay, 'starts_at' => DAY.' 10:00']);
        expect(($this->slots)())->not->toContain('10:30')->not->toContain('16:00')->toContain('09:00');
    });

    it('ignora citas canceladas, no llegó y de otro barbero', function () {
        ($this->book)('10:00')->update(['status' => AppointmentStatus::Canceled]);
        ($this->book)('11:00')->update(['status' => AppointmentStatus::NoShow]);
        ($this->book)('10:00', 20, Barber::factory()->create());
        expect(($this->valid)('10:00'))->toBeTrue()->and(($this->valid)('11:00'))->toBeTrue();
    });
});

describe('hueco libre mínimo', function () {
    it('exige exactamente hueco_libre_minimo tras la cita anterior', function () {
        ($this->book)('10:00'); // bloque termina 10:25
        expect(($this->valid)('10:44'))->toBeFalse()->and(($this->valid)('10:45'))->toBeTrue();
    });

    it('exige hueco_libre_minimo antes de la cita siguiente', function () {
        ($this->book)('11:00');
        // bloque 25 min: debe terminar a más tardar 10:40 → empezar 10:15
        expect(($this->valid)('10:15'))->toBeTrue()->and(($this->valid)('10:16'))->toBeFalse();
    });

    it('nunca permite dos citas seguidas', function () {
        ($this->book)('10:00');
        $slots = ($this->slots)();
        foreach (['10:00', '10:10', '10:20', '10:30', '10:40'] as $t) {
            expect($slots)->not->toContain($t);
        }
        expect($slots)->toContain('10:50');
    });

    it('el hueco es parametrizable', function () {
        app(SettingsService::class)->update(['hueco_libre_minimo' => 0]);
        ($this->book)('10:00');
        expect(($this->valid)('10:25'))->toBeTrue()->and(($this->valid)('10:24'))->toBeFalse();
    });

    it('la fila en espera no bloquea reservas (se reacomoda alrededor de las citas)', function () {
        ($this->book)('10:00')->update(['type' => 'fila', 'status' => AppointmentStatus::Queued]);
        expect(($this->valid)('10:00'))->toBeTrue();
    });

    it('no exige hueco contra el inicio ni el cierre del horario', function () {
        ($this->book)('12:30'); // termina 12:55, cierre 13:00
        expect(($this->valid)('09:00'))->toBeTrue();
    });

    it('lo que se atiende de la fila no cuenta para el hueco mínimo pero sí ocupa tiempo', function () {
        ($this->book)('10:00')->update(['type' => 'fila', 'status' => AppointmentStatus::InService]);
        expect(($this->valid)('10:25'))->toBeTrue()->and(($this->valid)('10:20'))->toBeFalse();
    });
});

describe('huecos abiertos para reserva', function () {
    beforeEach(function () {
        ($this->book)('09:00');            // bloque 09:00-09:25
        ($this->book)('10:00');            // siguiente a las 10:00
        // espacio libre entre ambas: 09:25-10:00 (35 min)
    });

    it('sin hueco abierto no cabe nada entre dos citas separadas por 35 min', function () {
        expect(($this->valid)('09:25', 10))->toBeFalse();
    });

    it('un hueco abierto permite llenarlo por completo', function () {
        GapOpening::create(['barber_id' => $this->barber->id, 'starts_at' => DAY.' 09:25', 'ends_at' => DAY.' 10:00']);
        // 30 min + 5 limpieza = 35 → ocupa exactamente 09:25-10:00
        expect(($this->valid)('09:25', 30))->toBeTrue();
    });

    it('un hueco cerrado ya no exime la regla', function () {
        GapOpening::create(['barber_id' => $this->barber->id, 'starts_at' => DAY.' 09:25', 'ends_at' => DAY.' 10:00', 'closed_at' => now()]);
        expect(($this->valid)('09:25', 30))->toBeFalse();
    });

    it('el bloque debe quedar completo dentro del hueco abierto', function () {
        GapOpening::create(['barber_id' => $this->barber->id, 'starts_at' => DAY.' 09:25', 'ends_at' => DAY.' 09:50']);
        expect(($this->valid)('09:25', 30))->toBeFalse(); // termina 10:00, se sale del hueco
    });

    it('el hueco abierto no permite cruzar una cita', function () {
        GapOpening::create(['barber_id' => $this->barber->id, 'starts_at' => DAY.' 09:00', 'ends_at' => DAY.' 11:00']);
        expect(($this->valid)('09:50', 30))->toBeFalse();
    });

    it('el hueco abierto de otro barbero no aplica', function () {
        GapOpening::create(['barber_id' => Barber::factory()->create()->id, 'starts_at' => DAY.' 09:25', 'ends_at' => DAY.' 10:00']);
        expect(($this->valid)('09:25', 30))->toBeFalse();
    });
});

describe('ventana de reserva', function () {
    it('respeta la anticipación mínima', function () {
        $now = CarbonImmutable::parse(DAY.' 08:30'); // mínima 60 → desde 09:30
        $slots = $this->av->slotsForBarber($this->barber, CarbonImmutable::parse(DAY), 20, $now)->map->format('H:i');
        expect($slots->first())->toBe('09:30');
    });

    it('respeta la anticipación máxima', function () {
        $now = CarbonImmutable::parse('2026-11-23 08:00'); // +14 días = 2026-12-07 08:00 → lunes ya no entra
        expect($this->av->slotsForBarber($this->barber, CarbonImmutable::parse(DAY), 20, $now))->toBeEmpty();
        $now = CarbonImmutable::parse('2026-11-23 12:00'); // +14 días = 2026-12-07 12:00 → entran hasta 12:00
        $slots = $this->av->slotsForBarber($this->barber, CarbonImmutable::parse(DAY), 20, $now)->map->format('H:i');
        expect($slots->last())->toBe('12:00');
    });

    it('availableDates lista solo días con horas', function () {
        $dates = $this->av->availableDates(20, $this->now)->map->toDateString()->all();
        expect($dates)->toBe(['2026-12-07', '2026-12-14']); // solo lunes abiertos dentro de 14 días
    });
});

describe('selección de barbero', function () {
    it('asigna al barbero con menos minutos agendados ese día', function () {
        $other = Barber::factory()->create();
        ($this->book)('09:00', 40);            // barbero 1: 40 min
        ($this->book)('09:00', 20, $other);    // barbero 2: 20 min
        $picked = $this->av->pickBarber(CarbonImmutable::parse(DAY.' 15:00'), 20, $this->now);
        expect($picked->id)->toBe($other->id);
    });

    it('en empate elige el de menor id', function () {
        $other = Barber::factory()->create();
        $picked = $this->av->pickBarber(CarbonImmutable::parse(DAY.' 15:00'), 20, $this->now);
        expect($picked->id)->toBe($this->barber->id)->and($other->id)->toBeGreaterThan($this->barber->id);
    });

    it('solo considera barberos que tienen el hueco aunque tengan más carga', function () {
        $other = Barber::factory()->create();
        ($this->book)('14:50');                 // barbero 1: 20 min, pero ocupado a las 15:00
        ($this->book)('09:00', 40, $other);     // barbero 2: 40 min, libre a las 15:00
        $picked = $this->av->pickBarber(CarbonImmutable::parse(DAY.' 15:00'), 20, $this->now);
        expect($picked->id)->toBe($other->id);
    });

    it('devuelve null si ningún barbero tiene el hueco', function () {
        ($this->book)('14:50');
        expect($this->av->pickBarber(CarbonImmutable::parse(DAY.' 15:00'), 20, $this->now))->toBeNull();
    });

    it('ignora barberos inactivos', function () {
        $this->barber->update(['is_active' => false]);
        expect($this->av->pickBarber(CarbonImmutable::parse(DAY.' 15:00'), 20, $this->now))->toBeNull();
    });

    it('slotsForDate une las horas de todos los barberos', function () {
        $other = Barber::factory()->create();
        ($this->book)('10:00');                 // el barbero 1 pierde ~10:00-10:40
        $slots = $this->av->slotsForDate(CarbonImmutable::parse(DAY), 20, $this->now)->map->format('H:i');
        expect($slots)->toContain('10:00')      // el barbero 2 sí atiende a las 10:00
            ->and($slots->unique()->count())->toBe($slots->count());
    });
});
