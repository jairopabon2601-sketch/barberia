<?php

namespace App\Services\Availability;

use App\Enums\AppointmentType;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\GapOpening;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Foto de lo que ocupa la agenda de un barbero en un día: citas (con su
 * limpieza), contingencias y huecos abiertos. Se carga una vez por día y se
 * reutiliza para evaluar muchas horas candidatas.
 */
final class DayContext
{
    /**
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable}>  $ranges  horario de atención
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable, booking: bool}>  $occupied  bloques = inicio..fin+limpieza
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable}>  $contingencies
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable}>  $openGaps
     */
    public function __construct(
        public readonly array $ranges,
        public readonly array $occupied,
        public readonly array $contingencies,
        public readonly array $openGaps,
        public readonly int $bookedMinutes,
    ) {}

    /** @param list<array{start: CarbonImmutable, end: CarbonImmutable}> $ranges */
    public static function load(Barber $barber, CarbonInterface $date, array $ranges, int $cleanup, bool $lock = false, ?int $ignoreAppointmentId = null): self
    {
        $dayStart = CarbonImmutable::instance($date)->startOfDay();
        $dayEnd = $dayStart->addDay();

        $appointments = Appointment::query()
            ->where('barber_id', $barber->id)
            ->blocking()
            ->where('starts_at', '<', $dayEnd)
            ->where('ends_at', '>=', $dayStart)
            ->when($ignoreAppointmentId, fn ($q) => $q->whereKeyNot($ignoreAppointmentId))
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->get();

        $occupied = [];
        $booked = 0;
        foreach ($appointments as $a) {
            $occupied[] = [
                'start' => CarbonImmutable::instance($a->starts_at),
                'end' => CarbonImmutable::instance($a->ends_at)->addMinutes($cleanup),
                'booking' => $a->type === AppointmentType::Booking,
            ];
            $booked += $a->durationMinutes();
        }

        $contingencies = array_values(Contingency::query()
            ->where('barber_id', $barber->id)
            ->where('starts_at', '<', $dayEnd)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $dayStart))
            ->get()
            ->map(fn (Contingency $c) => [
                'start' => CarbonImmutable::instance($c->starts_at),
                'end' => $c->ends_at ? CarbonImmutable::instance($c->ends_at) : $dayEnd,
            ])->all());

        $openGaps = array_values(GapOpening::query()
            ->where('barber_id', $barber->id)
            ->active()
            ->where('starts_at', '<', $dayEnd)
            ->where('ends_at', '>', $dayStart)
            ->get()
            ->map(fn (GapOpening $g) => [
                'start' => CarbonImmutable::instance($g->starts_at),
                'end' => CarbonImmutable::instance($g->ends_at),
            ])->all());

        return new self($ranges, $occupied, $contingencies, $openGaps, $booked);
    }
}
