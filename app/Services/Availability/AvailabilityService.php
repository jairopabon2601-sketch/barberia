<?php

namespace App\Services\Availability;

use App\Models\Barber;
use App\Services\ScheduleService;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Regla de disponibilidad (núcleo). Una hora H es válida para una cita de
 * duración D con un barbero si, con C = tiempo_limpieza y G = hueco_libre_minimo:
 *
 *  1. [H, H + D + C] cabe dentro de UN rango del horario de atención
 *     (no cruza la pausa de almuerzo ni el cierre).
 *  2. No se cruza con otra cita (ocupa inicio..fin+C) ni con una contingencia.
 *  3. Quedan al menos G minutos libres entre la cita anterior (contando su
 *     limpieza) y H, y entre H + D + C y la cita siguiente, EXCEPTO si el
 *     bloque [H, H + D + C] queda por completo dentro de un hueco abierto
 *     para reserva. Solo las citas reservadas (tipo "cita") cuentan para G.
 *
 * Además, H debe respetar la anticipación mínima y máxima.
 */
class AvailabilityService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly ScheduleService $schedules,
    ) {}

    /**
     * Horas válidas (según el intervalo configurado) para un barbero en una fecha.
     * Con $staff = true (el barbero o el administrador mueven una reserva) no se exige la
     * anticipación mínima ni la máxima del cliente: basta con que la hora sea futura.
     *
     * @return Collection<int, CarbonImmutable>
     */
    public function slotsForBarber(Barber $barber, CarbonInterface $date, int $duration, ?CarbonInterface $now = null, ?int $ignoreAppointmentId = null, bool $staff = false): Collection
    {
        $now = $this->now($now);
        $date = CarbonImmutable::instance($date)->startOfDay();
        $ctx = $this->context($barber, $date, false, $ignoreAppointmentId);

        return $this->slotsFromContext($ctx, $duration, $now, $staff);
    }

    /**
     * Horas válidas con al menos un barbero activo (unión), sin repetir.
     *
     * @return Collection<int, CarbonImmutable>
     */
    public function slotsForDate(CarbonInterface $date, int $duration, ?CarbonInterface $now = null, ?int $ignoreAppointmentId = null): Collection
    {
        $now = $this->now($now);
        $date = CarbonImmutable::instance($date)->startOfDay();

        return $this->activeBarbers()
            ->flatMap(fn (Barber $b) => $this->slotsFromContext($this->context($b, $date, false, $ignoreAppointmentId), $duration, $now))
            ->unique(fn (CarbonImmutable $t) => $t->timestamp)
            ->sortBy(fn (CarbonImmutable $t) => $t->timestamp)
            ->values();
    }

    /**
     * Fechas con al menos una hora disponible dentro de la ventana de reserva.
     *
     * @return Collection<int, CarbonImmutable>
     */
    public function availableDates(int $duration, ?CarbonInterface $now = null, ?int $ignoreAppointmentId = null): Collection
    {
        $now = $this->now($now);
        $days = (int) $this->settings->get('anticipacion_maxima');
        $dates = collect();

        for ($i = 0; $i <= $days; $i++) {
            $date = $now->startOfDay()->addDays($i);
            if ($this->slotsForDate($date, $duration, $now, $ignoreAppointmentId)->isNotEmpty()) {
                $dates->push($date);
            }
        }

        return $dates;
    }

    /**
     * Días de la ventana de reserva en que algún barbero activo atiende
     * (aunque no queden horas): son los días para los que se puede reservar
     * o inscribirse en la lista de espera.
     *
     * @return Collection<int, CarbonImmutable>
     */
    public function openDays(?CarbonInterface $now = null): Collection
    {
        $now = $this->now($now);
        $days = (int) $this->settings->get('anticipacion_maxima');
        $barbers = $this->activeBarbers();
        $dates = collect();

        for ($i = 0; $i <= $days; $i++) {
            $date = $now->startOfDay()->addDays($i);
            if ($barbers->contains(fn (Barber $b) => $this->schedules->isOpen($b, $date))) {
                $dates->push($date);
            }
        }

        return $dates;
    }

    /** ¿Es válida la hora exacta $start para ese barbero? Con $lock lee las citas con bloqueo (FOR UPDATE). */
    public function isSlotValid(Barber $barber, CarbonInterface $start, int $duration, ?CarbonInterface $now = null, bool $lock = false, ?int $ignoreAppointmentId = null, bool $staff = false): bool
    {
        $start = CarbonImmutable::instance($start);
        $ctx = $this->context($barber, $start, $lock, $ignoreAppointmentId);

        return $this->withinBookingWindow($start, $this->now($now), $staff) && $this->fits($ctx, $start, $duration);
    }

    /**
     * Barbero con el hueco y menos minutos agendados ese día (empate: el de menor id).
     * Con $lock bloquea las filas de los barberos candidatos para serializar reservas.
     */
    public function pickBarber(CarbonInterface $start, int $duration, ?CarbonInterface $now = null, bool $lock = false, ?int $ignoreAppointmentId = null): ?Barber
    {
        $start = CarbonImmutable::instance($start);
        $now = $this->now($now);

        if (! $this->withinBookingWindow($start, $now)) {
            return null;
        }

        $best = null;
        foreach ($this->activeBarbers($lock) as $barber) {
            $ctx = $this->context($barber, $start, $lock, $ignoreAppointmentId);
            if (! $this->fits($ctx, $start, $duration)) {
                continue;
            }
            if ($best === null || $ctx->bookedMinutes < $best['minutes']) {
                $best = ['barber' => $barber, 'minutes' => $ctx->bookedMinutes];
            }
        }

        return $best['barber'] ?? null;
    }

    // ------------------------------------------------------------------

    private function now(?CarbonInterface $now): CarbonImmutable
    {
        return CarbonImmutable::instance($now ?? now());
    }

    /** @return Collection<int, Barber> */
    private function activeBarbers(bool $lock = false): Collection
    {
        return Barber::active()->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
    }

    private function context(Barber $barber, CarbonInterface $date, bool $lock = false, ?int $ignoreAppointmentId = null): DayContext
    {
        return DayContext::load(
            $barber,
            $date,
            $this->schedules->rangesFor($barber, $date),
            (int) $this->settings->get('tiempo_limpieza'),
            $lock,
            $ignoreAppointmentId,
        );
    }

    private function withinBookingWindow(CarbonImmutable $start, CarbonImmutable $now, bool $staff = false): bool
    {
        if ($staff) {
            return $start >= $now;
        }

        $earliest = $now->addMinutes((int) $this->settings->get('anticipacion_minima'));
        $latest = $now->addDays((int) $this->settings->get('anticipacion_maxima'));

        return $start >= $earliest && $start <= $latest;
    }

    /** @return Collection<int, CarbonImmutable> */
    private function slotsFromContext(DayContext $ctx, int $duration, CarbonImmutable $now, bool $staff = false): Collection
    {
        $interval = max(1, (int) $this->settings->get('intervalo_horarios'));
        $slots = collect();

        foreach ($ctx->ranges as $range) {
            for ($t = $range['start']; $t < $range['end']; $t = $t->addMinutes($interval)) {
                if ($this->withinBookingWindow($t, $now, $staff) && $this->fits($ctx, $t, $duration)) {
                    $slots->push($t);
                }
            }
        }

        return $slots;
    }

    /** Reglas 1 a 3 sobre un día ya cargado (sin anticipación). */
    private function fits(DayContext $ctx, CarbonImmutable $start, int $duration): bool
    {
        $blockEnd = $start->addMinutes($duration + (int) $this->settings->get('tiempo_limpieza'));
        $gap = (int) $this->settings->get('hueco_libre_minimo');

        // 1. Cabe en un rango del horario.
        $inRange = false;
        foreach ($ctx->ranges as $r) {
            if ($start >= $r['start'] && $blockEnd <= $r['end']) {
                $inRange = true;
                break;
            }
        }
        if (! $inRange) {
            return false;
        }

        // 2. No se cruza con citas ni contingencias.
        foreach ([...$ctx->occupied, ...$ctx->contingencies] as $b) {
            if ($start < $b['end'] && $blockEnd > $b['start']) {
                return false;
            }
        }

        // 3. Hueco libre mínimo con la cita anterior y la siguiente (salvo hueco abierto).
        foreach ($ctx->openGaps as $g) {
            if ($start >= $g['start'] && $blockEnd <= $g['end']) {
                return true;
            }
        }
        foreach ($ctx->occupied as $b) {
            if (! $b['booking']) {
                continue;
            }
            if ($b['end'] <= $start && ($start->getTimestamp() - $b['end']->getTimestamp()) / 60 < $gap) {
                return false;
            }
            if ($b['start'] >= $blockEnd && ($b['start']->getTimestamp() - $blockEnd->getTimestamp()) / 60 < $gap) {
                return false;
            }
        }

        return true;
    }
}
