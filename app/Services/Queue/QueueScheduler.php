<?php

namespace App\Services\Queue;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Services\ScheduleService;
use App\Services\SettingsService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Estima cuándo se atiende cada persona de la fila de un barbero hoy.
 * Simula una línea de tiempo desde "ahora": respeta el horario (pausa de
 * almuerzo y cierre), lo que se está atendiendo, las citas reservadas y las
 * contingencias. La fila cede ante las citas: si una persona no cabe antes de
 * la próxima cita, espera hasta que esta termine.
 */
class QueueScheduler
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly ScheduleService $schedules,
    ) {}

    /**
     * @return array{slots: array<int, array{start: CarbonImmutable, end: CarbonImmutable}>, overflow: list<int>, candidate: array{start: CarbonImmutable, end: CarbonImmutable}|null}
     *                                                                                                                                                                                 slots: por id de cita-fila; overflow: ids que no caben hoy; candidate: dónde caería una persona nueva de $extraDuration min (null si no cabe hoy).
     */
    public function plan(Barber $barber, CarbonInterface $now, ?int $extraDuration = null): array
    {
        $now = CarbonImmutable::instance($now)->startOfMinute();
        $day = $now->startOfDay();
        $cleanup = (int) $this->settings->get('tiempo_limpieza');
        $ranges = $this->schedules->rangesFor($barber, $now);
        $blocks = $this->blocks($barber, $day, $now, $cleanup);

        $queue = Appointment::query()
            ->where('barber_id', $barber->id)
            ->where('type', AppointmentType::Queue->value)
            ->where('status', AppointmentStatus::Queued->value)
            ->orderBy('id')
            ->get();

        $cursor = $now;
        $slots = [];
        $overflow = [];

        foreach ($queue as $entry) {
            $duration = $entry->durationMinutes();
            $start = $this->place($cursor, $duration, $cleanup, $ranges, $blocks);
            if ($start === null) {
                $overflow[] = $entry->id;

                continue;
            }
            $slots[$entry->id] = ['start' => $start, 'end' => $start->addMinutes($duration)];
            $cursor = $start->addMinutes($duration + $cleanup);
        }

        $candidate = null;
        if ($extraDuration !== null) {
            $start = $this->place($cursor, $extraDuration, $cleanup, $ranges, $blocks);
            $candidate = $start ? ['start' => $start, 'end' => $start->addMinutes($extraDuration)] : null;
        }

        return ['slots' => $slots, 'overflow' => $overflow, 'candidate' => $candidate];
    }

    /** ¿Puede esta persona empezar ya mismo sin chocar con una cita, contingencia o con el cierre? */
    public function canStartNow(Barber $barber, int $duration, CarbonInterface $now): bool
    {
        $now = CarbonImmutable::instance($now)->startOfMinute();
        $cleanup = (int) $this->settings->get('tiempo_limpieza');
        $start = $this->place(
            $now,
            $duration,
            $cleanup,
            $this->schedules->rangesFor($barber, $now),
            $this->blocks($barber, $now->startOfDay(), $now, $cleanup),
        );

        return $start !== null && $start->equalTo($now);
    }

    /** Guarda en la cita los inicios y fines estimados de la fila. */
    public function persist(Barber $barber, CarbonInterface $now): void
    {
        foreach ($this->plan($barber, $now)['slots'] as $id => $slot) {
            Appointment::whereKey($id)->update(['starts_at' => $slot['start'], 'ends_at' => $slot['end']]);
        }
    }

    // ------------------------------------------------------------------

    /** @return list<array{start: CarbonImmutable, end: CarbonImmutable}> */
    private function blocks(Barber $barber, CarbonImmutable $day, CarbonImmutable $now, int $cleanup): array
    {
        $blocks = [];

        Appointment::query()
            ->where('barber_id', $barber->id)
            ->blocking()
            ->where('status', '!=', AppointmentStatus::Completed->value)
            ->where('starts_at', '<', $day->addDay())
            ->where('ends_at', '>=', $day)
            ->get()
            ->each(function (Appointment $a) use (&$blocks, $now, $cleanup) {
                $end = CarbonImmutable::instance($a->ends_at);
                if ($a->status === AppointmentStatus::InService && $end < $now) {
                    $end = $now; // se pasó del tiempo estimado: sigue ocupado ahora
                }
                $blocks[] = ['start' => CarbonImmutable::instance($a->starts_at), 'end' => $end->addMinutes($cleanup)];
            });

        Contingency::query()
            ->where('barber_id', $barber->id)
            ->where('starts_at', '<', $day->addDay())
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $day))
            ->get()
            ->each(function (Contingency $c) use (&$blocks, $day) {
                $blocks[] = [
                    'start' => CarbonImmutable::instance($c->starts_at),
                    'end' => $c->ends_at ? CarbonImmutable::instance($c->ends_at) : $day->addDay(),
                ];
            });

        return $blocks;
    }

    /**
     * Primera hora >= $cursor donde cabe [t, t + d + limpieza] dentro de un rango
     * del horario y sin cruzar bloques. null si no cabe hoy.
     *
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable}>  $ranges
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable}>  $blocks
     */
    private function place(CarbonImmutable $cursor, int $duration, int $cleanup, array $ranges, array $blocks): ?CarbonImmutable
    {
        $t = $cursor;

        for ($i = 0; $i < 500; $i++) {
            $range = null;
            foreach ($ranges as $r) {
                if ($t < $r['end']) {
                    $range = $r;
                    break;
                }
            }
            if ($range === null) {
                return null;
            }
            if ($t < $range['start']) {
                $t = $range['start'];
            }

            $end = $t->addMinutes($duration + $cleanup);
            if ($end > $range['end']) {
                $t = $range['end']; // no cabe en este rango: probar el siguiente

                continue;
            }

            $moved = false;
            foreach ($blocks as $b) {
                if ($t < $b['end'] && $end > $b['start']) {
                    $t = $b['end'];
                    $moved = true;
                    break;
                }
            }
            if (! $moved) {
                return $t;
            }
        }

        return null;
    }
}
