<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\GapOpening;
use App\Models\Service;
use App\Support\Tx;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Huecos libres entre citas que el barbero abre para reserva en la web.
 * Solo se pueden abrir huecos "acotados": que terminan en una cita o
 * contingencia (no el resto libre del día), para no anular el hueco mínimo.
 */
class GapService
{
    public function __construct(
        private readonly ScheduleService $schedules,
        private readonly SettingsService $settings,
        private readonly WaitlistService $waitlist,
    ) {}

    /**
     * Huecos libres de hoy desde $now, con su apertura activa si la tienen.
     *
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, minutes: int, opening: GapOpening|null}>
     */
    public function freeIntervals(Barber $barber, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->startOfMinute();
        $day = $now->startOfDay();
        $blocks = $this->blocks($barber, $day);
        $minLen = $this->minLength();
        $openings = GapOpening::where('barber_id', $barber->id)->active()
            ->where('starts_at', '<', $day->addDay())->where('ends_at', '>', $day)->get();

        $out = [];
        foreach ($this->schedules->rangesFor($barber, $now) as $range) {
            $cursor = $range['start'] > $now ? $range['start'] : $now;
            if ($cursor >= $range['end']) {
                continue;
            }
            $inRange = array_filter($blocks, fn ($b) => $b['end'] > $cursor && $b['start'] < $range['end']);
            usort($inRange, fn ($a, $b) => $a['start'] <=> $b['start']);

            foreach ($inRange as $b) {
                if ($b['start'] > $cursor) {
                    $this->push($out, $cursor, $b['start'], $minLen, $openings); // acotado por $b
                }
                if ($b['end'] > $cursor) {
                    $cursor = $b['end'];
                }
            }
            // el tramo final hasta el cierre/almuerzo NO es un hueco acotado
        }

        return $out;
    }

    /** @throws BookingRuleException */
    public function open(Barber $barber, CarbonInterface $start, CarbonInterface $end, bool $automatic = false, ?CarbonInterface $now = null): GapOpening
    {
        $start = CarbonImmutable::instance($start);
        $end = CarbonImmutable::instance($end);

        $opening = Tx::run(function () use ($barber, $start, $end, $automatic, $now) {
            Barber::whereKey($barber->id)->lockForUpdate()->first();

            $match = collect($this->freeIntervals($barber, $now))->first(
                fn ($g) => $start >= $g['start'] && $end <= $g['end'] && $end > $start
            );
            if (! $match) {
                throw new BookingRuleException('Ese hueco ya no está libre.');
            }
            if ($match['opening']) {
                throw new BookingRuleException('Ese hueco ya está abierto.');
            }
            if ($end->diffInMinutes($start, true) < $this->minLength()) {
                throw new BookingRuleException('El hueco es muy corto para algún servicio.');
            }

            return GapOpening::create([
                'barber_id' => $barber->id,
                'starts_at' => $start,
                'ends_at' => $end,
                'is_automatic' => $automatic,
            ]);
        });

        // el hueco abierto se ofrece también a la lista de espera
        $this->waitlist->offerFreedSlot($start, $now);

        return $opening;
    }

    /** Cierra un hueco abierto, siempre que nadie lo haya reservado. */
    public function close(GapOpening $opening, ?CarbonInterface $now = null): GapOpening
    {
        return Tx::run(function () use ($opening, $now) {
            Barber::whereKey($opening->barber_id)->lockForUpdate()->first();
            $locked = GapOpening::whereKey($opening->id)->lockForUpdate()->firstOrFail();

            if ($locked->closed_at) {
                return $locked;
            }
            if ($this->isBooked($locked)) {
                throw new BookingRuleException('Ya hay una reserva en ese hueco: no se puede cerrar.');
            }
            $locked->update(['closed_at' => CarbonImmutable::instance($now ?? now())]);

            return $locked;
        });
    }

    public function isBooked(GapOpening $opening): bool
    {
        return Appointment::where('barber_id', $opening->barber_id)
            ->blocking()
            ->where('starts_at', '<', $opening->ends_at)
            ->where('ends_at', '>', $opening->starts_at)
            ->exists();
    }

    /**
     * Apertura automática: abre a la web los huecos que empiezan en los
     * próximos X minutos (regla apertura_automatica_huecos). Devuelve cuántos abrió.
     */
    public function autoOpen(?CarbonInterface $now = null): int
    {
        $minutes = $this->settings->get('apertura_automatica_huecos');
        if ($minutes === null) {
            return 0;
        }
        $now = CarbonImmutable::instance($now ?? now())->startOfMinute();
        $opened = 0;

        foreach (Barber::active()->get() as $barber) {
            foreach ($this->freeIntervals($barber, $now) as $gap) {
                if ($gap['opening'] || $gap['start'] > $now->addMinutes($minutes)) {
                    continue;
                }
                try {
                    $this->open($barber, $gap['start'], $gap['end'], true, $now);
                    $opened++;
                } catch (BookingRuleException) {
                }
            }
        }

        return $opened;
    }

    // ------------------------------------------------------------------

    private function minLength(): int
    {
        return (int) Service::active()->min('duration_minutes') + (int) $this->settings->get('tiempo_limpieza');
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable, minutes: int, opening: GapOpening|null}>  $out
     * @param  Collection<int, GapOpening>  $openings
     */
    private function push(array &$out, CarbonImmutable $start, CarbonImmutable $end, int $minLen, Collection $openings): void
    {
        $minutes = (int) $start->diffInMinutes($end, true);
        if ($minutes < $minLen) {
            return;
        }
        $opening = $openings->first(fn (GapOpening $o) => $o->starts_at <= $start && $o->ends_at >= $end);
        $out[] = ['start' => $start, 'end' => $end, 'minutes' => $minutes, 'opening' => $opening];
    }

    /** @return list<array{start: CarbonImmutable, end: CarbonImmutable}> */
    private function blocks(Barber $barber, CarbonImmutable $day): array
    {
        $cleanup = (int) $this->settings->get('tiempo_limpieza');
        $blocks = [];

        Appointment::where('barber_id', $barber->id)->blocking()
            ->where('status', '!=', AppointmentStatus::Completed->value)
            ->where('starts_at', '<', $day->addDay())->where('ends_at', '>=', $day)->get()
            ->each(function (Appointment $a) use (&$blocks, $cleanup) {
                $blocks[] = ['start' => CarbonImmutable::instance($a->starts_at), 'end' => CarbonImmutable::instance($a->ends_at)->addMinutes($cleanup)];
            });

        Contingency::where('barber_id', $barber->id)
            ->where('starts_at', '<', $day->addDay())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $day))->get()
            ->each(function (Contingency $c) use (&$blocks, $day) {
                $blocks[] = ['start' => CarbonImmutable::instance($c->starts_at), 'end' => $c->ends_at ? CarbonImmutable::instance($c->ends_at) : $day->addDay()];
            });

        return $blocks;
    }
}
