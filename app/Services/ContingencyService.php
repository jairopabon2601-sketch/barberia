<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Enums\ContingencyType;
use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Services\Queue\QueueScheduler;
use App\Support\Tx;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Contingencias de un barbero. Mientras una está activa el motor de
 * disponibilidad bloquea su agenda (no entran reservas nuevas).
 *
 *  - Pausar: sin hora de fin. Al reanudar, los turnos se corren consumiendo
 *    primero los huecos libres entre citas; lo que ya no cabe hoy se cancela
 *    con enlace para reprogramar.
 *  - Posponer: bloquea X minutos; cada cita afectada pasa a "pospuesto" con una
 *    hora propuesta y el cliente confirma o elige otra con su enlace firmado.
 *  - Cancelar el día: cancela todos los turnos del día (con enlace para reprogramar).
 */
class ContingencyService
{
    public function __construct(
        private readonly QueueScheduler $scheduler,
        private readonly ScheduleService $schedules,
        private readonly SettingsService $settings,
        private readonly BookingNotifier $notifier,
    ) {}

    public function active(Barber $barber, ?CarbonInterface $now = null): ?Contingency
    {
        $now = CarbonImmutable::instance($now ?? now());

        return Contingency::where('barber_id', $barber->id)
            ->activeAt($now)
            ->latest('starts_at')->first();
    }

    /** @throws BookingRuleException */
    public function pause(Barber $barber, ?string $reason = null, ?CarbonInterface $now = null): Contingency
    {
        $now = CarbonImmutable::instance($now ?? now())->startOfMinute();

        return Tx::run(function () use ($barber, $reason, $now) {
            $this->lock($barber);
            $this->assertNoActive($barber, $now);

            return $this->record($barber, ContingencyType::Pause, $reason, $now, null);
        });
    }

    /**
     * Reanuda la pausa y corre los turnos.
     *
     * @return array{contingency: Contingency, minutes: int, moved: int, canceled: int}
     */
    public function resume(Contingency $contingency, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->startOfMinute();
        if ($contingency->type !== ContingencyType::Pause || $contingency->ends_at) {
            throw new BookingRuleException('Esa pausa ya no está activa.');
        }
        $barber = $contingency->barber;

        [$changes, $minutes] = Tx::run(function () use ($contingency, $barber, $now) {
            $this->lock($barber);
            $locked = Contingency::whereKey($contingency->id)->lockForUpdate()->firstOrFail();
            if ($locked->ends_at) {
                throw new BookingRuleException('Esa pausa ya no está activa.');
            }
            if (CarbonImmutable::instance($locked->starts_at) < $now->startOfDay()) {
                // Pausa de un día anterior que nadie reanudó: se cierra al final de
                // ese día y no se corre nada (esas citas ya pasaron).
                $end = $locked->effectiveEnd();
                $locked->update(['ends_at' => $end]);

                return [['moved' => collect(), 'canceled' => collect()], (int) CarbonImmutable::instance($locked->starts_at)->diffInMinutes($end, true)];
            }
            $locked->update(['ends_at' => $now]);
            $changes = $this->reflow($barber, CarbonImmutable::instance($locked->starts_at), $now, pending: false);

            return [$changes, (int) CarbonImmutable::instance($locked->starts_at)->diffInMinutes($now, true)];
        });

        $this->announce($changes, 'shifted');

        return ['contingency' => $contingency->fresh(), 'minutes' => $minutes, 'moved' => $changes['moved']->count(), 'canceled' => $changes['canceled']->count()];
    }

    /**
     * Posponer: el barbero se retrasa $minutes. Bloquea ese lapso y propone nueva
     * hora a las citas afectadas.
     *
     * @return array{contingency: Contingency, moved: int, canceled: int}
     */
    public function postpone(Barber $barber, int $minutes, ?string $reason = null, ?CarbonInterface $now = null): array
    {
        if ($minutes < 5 || $minutes > 480) {
            throw new BookingRuleException('El retraso debe ser entre 5 minutos y 8 horas.');
        }
        $now = CarbonImmutable::instance($now ?? now())->startOfMinute();
        $end = $now->addMinutes($minutes);

        [$contingency, $changes] = Tx::run(function () use ($barber, $reason, $now, $end) {
            $this->lock($barber);
            $this->assertNoActive($barber, $now);
            $contingency = $this->record($barber, ContingencyType::Postpone, $reason, $now, $end);

            return [$contingency, $this->reflow($barber, $now, $end, pending: true)];
        });

        $this->announce($changes, 'postponed');

        return ['contingency' => $contingency, 'moved' => $changes['moved']->count(), 'canceled' => $changes['canceled']->count()];
    }

    /**
     * Cierra las pausas que quedaron abiertas de días anteriores (el barbero no
     * tocó Reanudar). Cada una termina al final del día en que empezó. Corre en
     * una tarea programada poco después de medianoche.
     */
    public function closeStalePauses(?CarbonInterface $now = null): int
    {
        $today = CarbonImmutable::instance($now ?? now())->startOfDay();
        $closed = 0;

        Contingency::where('type', ContingencyType::Pause->value)
            ->whereNull('ends_at')
            ->where('starts_at', '<', $today)
            ->get()
            ->each(function (Contingency $c) use (&$closed) {
                $c->update(['ends_at' => $c->effectiveEnd()]);
                $closed++;
            });

        return $closed;
    }

    /** Cuántos turnos se cancelarían (para mostrar antes de confirmar). */
    public function previewCancelDay(Barber $barber, CarbonInterface $date, ?CarbonInterface $now = null): int
    {
        [$from, $to] = $this->dayWindow($date, $now);

        return $this->dayAppointments($barber, $from, $to)->count();
    }

    /**
     * Cancela el día (hoy desde ahora, o una fecha futura completa).
     *
     * @return array{contingency: Contingency, canceled: int}
     */
    public function cancelDay(Barber $barber, CarbonInterface $date, ?string $reason = null, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now())->startOfMinute();
        [$from, $to] = $this->dayWindow($date, $now);

        [$contingency, $canceled] = Tx::run(function () use ($barber, $reason, $from, $to, $now) {
            $this->lock($barber);
            $this->assertNoActive($barber, $from > $now ? $from : $now, $to);
            $contingency = $this->record($barber, ContingencyType::CancelDay, $reason, $from, $to);

            $canceled = $this->dayAppointments($barber, $from, $to);
            foreach ($canceled as $a) {
                $a->update(['status' => AppointmentStatus::Canceled, 'canceled_by' => 'barbero', 'cancel_reason' => $reason ?: 'Contingencia: día cancelado']);
            }

            return [$contingency, $canceled];
        });

        $this->announce(['moved' => collect(), 'canceled' => $canceled], null);

        return ['contingency' => $contingency, 'canceled' => $canceled->count()];
    }

    // ------------------------------------------------------------------

    /**
     * Corre las citas afectadas a partir de $cursor consumiendo primero los
     * huecos libres: una cita solo se mueve si empieza antes de $cursor; en
     * cuanto una ya empieza después, el resto queda como estaba.
     * Lo que no cabe hoy (cierre) se cancela con enlace para reprogramar.
     *
     * @return array{moved: Collection<int, array{appointment: Appointment, old_start: CarbonImmutable}>, canceled: Collection<int, Appointment>}
     */
    private function reflow(Barber $barber, CarbonImmutable $from, CarbonImmutable $cursor, bool $pending): array
    {
        $cleanup = (int) $this->settings->get('tiempo_limpieza');
        $day = $from->startOfDay();
        $ranges = $this->schedules->rangesFor($barber, $from);

        $serving = Appointment::where('barber_id', $barber->id)->where('status', AppointmentStatus::InService->value)->first();
        if ($serving) {
            $free = CarbonImmutable::instance($serving->ends_at)->addMinutes($cleanup);
            if ($free > $cursor) {
                $cursor = $free;
            }
        }

        $citas = Appointment::with('customer', 'services')
            ->where('barber_id', $barber->id)
            ->where('type', AppointmentType::Booking->value)
            ->whereIn('status', [AppointmentStatus::Scheduled->value, AppointmentStatus::Postponed->value])
            ->where('starts_at', '>=', $day)->where('starts_at', '<', $day->addDay())
            ->orderBy('starts_at')->lockForUpdate()->get()
            ->filter(fn (Appointment $a) => CarbonImmutable::instance($a->ends_at)->addMinutes($cleanup) > $from);

        $moved = collect();
        $canceled = collect();

        foreach ($citas as $a) {
            $oldStart = CarbonImmutable::instance($a->starts_at);
            if ($oldStart >= $cursor && $canceled->isEmpty()) {
                break; // el hueco libre absorbió el retraso: el resto no se toca
            }

            $duration = $a->durationMinutes();
            $start = $canceled->isEmpty() ? $this->scheduler->place($cursor, $duration, $cleanup, $ranges, []) : null;

            if ($start === null) {
                $a->update(['status' => AppointmentStatus::Canceled, 'canceled_by' => 'barbero', 'cancel_reason' => 'Contingencia: no alcanzó a atenderse hoy']);
                $canceled->push($a);

                continue;
            }

            $a->update([
                'starts_at' => $start,
                'ends_at' => $start->addMinutes($duration),
                'status' => $pending ? AppointmentStatus::Postponed : AppointmentStatus::Scheduled,
            ]);
            $moved->push(['appointment' => $a, 'old_start' => $oldStart]);
            $cursor = $start->addMinutes($duration + $cleanup);
        }

        return ['moved' => $moved, 'canceled' => $canceled];
    }

    /**
     * Envía los mensajes a los clientes afectados (después de confirmar la transacción).
     *
     * @param  array{moved: Collection<int, array{appointment: Appointment, old_start: CarbonImmutable}>, canceled: Collection<int, Appointment>}  $changes
     */
    private function announce(array $changes, ?string $movedType): void
    {
        foreach ($changes['moved'] as $m) {
            $movedType === 'postponed'
                ? $this->notifier->postponed($m['appointment'], $m['old_start'])
                : $this->notifier->shifted($m['appointment'], $m['old_start']);
        }
        foreach ($changes['canceled'] as $a) {
            $this->notifier->dayCanceled($a);
        }
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function dayWindow(CarbonInterface $date, ?CarbonInterface $now): array
    {
        $now = CarbonImmutable::instance($now ?? now())->startOfMinute();
        $day = CarbonImmutable::instance($date)->startOfDay();
        if ($day < $now->startOfDay()) {
            throw new BookingRuleException('Ese día ya pasó.');
        }

        return [$day->isSameDay($now) ? $now : $day, $day->addDay()];
    }

    /**
     * Citas y fila que se cancelarían: todo lo pendiente del barbero en la ventana.
     * La fila solo es del día de hoy, así que al cancelar un día futuro no se toca.
     *
     * @return Collection<int, Appointment>
     */
    private function dayAppointments(Barber $barber, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return Appointment::with('customer', 'services')
            ->where('barber_id', $barber->id)
            ->whereIn('status', [AppointmentStatus::Scheduled->value, AppointmentStatus::Postponed->value, AppointmentStatus::Queued->value])
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('type', AppointmentType::Booking->value)->where('starts_at', '>=', $from)->where('starts_at', '<', $to))
                ->orWhere(fn ($q) => $q->queuedOn($from)))
            ->lockForUpdate()
            ->get();
    }

    private function lock(Barber $barber): void
    {
        Barber::whereKey($barber->id)->lockForUpdate()->first();
    }

    private function assertNoActive(Barber $barber, CarbonImmutable $from, ?CarbonImmutable $to = null): void
    {
        $overlap = Contingency::where('barber_id', $barber->id)
            ->overlapping($from, $to)
            ->exists();
        if ($overlap) {
            throw new BookingRuleException('Ya hay una contingencia activa para ese momento.');
        }
    }

    private function record(Barber $barber, ContingencyType $type, ?string $reason, CarbonImmutable $start, ?CarbonImmutable $end): Contingency
    {
        return Contingency::create([
            'barber_id' => $barber->id,
            'type' => $type,
            'reason' => filled($reason) ? mb_substr(trim($reason), 0, 255) : null,
            'starts_at' => $start,
            'ends_at' => $end,
        ]);
    }
}
