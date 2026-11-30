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
use Illuminate\Database\Eloquent\Builder;

/**
 * Lo que hace el barbero en su turno: botón "Siguiente", atender, finalizar
 * y marcar "no llegó".
 */
class AttendanceService
{
    public function __construct(
        private readonly QueueScheduler $scheduler,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Qué proponer ahora. kind:
     *  - serving: ya hay alguien en atención (mostrar "Finalizar").
     *  - cita:    hay una cita cuya hora llegó; overdue = pasó la tolerancia (preguntar "¿Llegó?").
     *  - fila:    primera persona de la fila cuyo servicio termina antes de la próxima cita.
     *  - paused:  hay una contingencia activa.
     *  - none:    nadie por ahora, o nadie de la fila cabe antes de la próxima cita (decide el barbero).
     *
     * @return array{kind: string, appointment: Appointment|null, overdue: bool, next_cita: Appointment|null, waiting: int, message: string}
     */
    public function next(Barber $barber, ?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $tolerance = (int) $this->settings->get('tolerancia_llegada');
        $serving = $this->base($barber)->where('status', AppointmentStatus::InService->value)->first();
        if ($serving) {
            return $this->result('serving', $serving, false, 'Atendiendo.');
        }

        $dayStart = $now->startOfDay();
        $dueCita = $this->base($barber)
            ->where('type', AppointmentType::Booking->value)
            ->whereIn('status', [AppointmentStatus::Scheduled->value, AppointmentStatus::Postponed->value])
            ->where('starts_at', '>=', $dayStart)
            ->where('starts_at', '<=', $now)
            ->orderBy('starts_at')
            ->first();

        $nextCita = $this->base($barber)
            ->where('type', AppointmentType::Booking->value)
            ->whereIn('status', [AppointmentStatus::Scheduled->value, AppointmentStatus::Postponed->value])
            ->where('starts_at', '>', $now)
            ->where('starts_at', '<', $dayStart->addDay())
            ->orderBy('starts_at')
            ->first();

        $queue = $this->base($barber)
            ->where('type', AppointmentType::Queue->value)
            ->where('status', AppointmentStatus::Queued->value)
            ->orderBy('id')
            ->get();
        $waiting = $queue->count();

        $paused = Contingency::where('barber_id', $barber->id)
            ->where('starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->exists();
        if ($paused) {
            return $this->result('paused', null, false, $this->pausedMessage($barber, $now), $nextCita, $waiting);
        }

        if ($dueCita) {
            $overdue = $now > CarbonImmutable::instance($dueCita->starts_at)->addMinutes($tolerance);

            return $this->result('cita', $dueCita, $overdue, $overdue ? '¿Llegó?' : 'Es la hora de esta cita.', $nextCita, $waiting);
        }

        foreach ($queue as $entry) {
            if ($this->scheduler->canStartNow($barber, $entry->durationMinutes(), $now)) {
                return $this->result('fila', $entry, false, 'Primero de la fila que cabe antes de la próxima cita.', $nextCita, $waiting);
            }
        }

        if ($waiting > 0) {
            $msg = $nextCita
                ? 'Nadie de la fila cabe antes de la cita de las '.$nextCita->starts_at->format('g:i a').'. Tú decides.'
                : 'Nadie de la fila cabe ahora (cierre o pausa). Tú decides.';

            return $this->result('none', null, false, $msg, $nextCita, $waiting);
        }

        return $this->result('none', null, false, $nextCita
            ? 'Sin clientes por ahora. Próxima cita a las '.$nextCita->starts_at->format('g:i a').'.'
            : 'Sin clientes por ahora.', $nextCita, $waiting);
    }

    /** "Atender": registra la llegada y empieza el servicio. */
    public function start(Appointment $appointment, ?CarbonInterface $now = null): Appointment
    {
        $now = CarbonImmutable::instance($now ?? now());

        return Tx::run(function () use ($appointment, $now) {
            Barber::whereKey($appointment->barber_id)->lockForUpdate()->first();
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [AppointmentStatus::Scheduled, AppointmentStatus::Postponed, AppointmentStatus::Queued], true)) {
                throw new BookingRuleException('Este turno ya no se puede atender.');
            }
            $busy = Appointment::where('barber_id', $locked->barber_id)->where('status', AppointmentStatus::InService->value)->exists();
            if ($busy) {
                throw new BookingRuleException('Ya estás atendiendo a alguien. Finalízalo primero.');
            }

            $duration = $locked->durationMinutes();
            $locked->update([
                'status' => AppointmentStatus::InService,
                'arrived_at' => $locked->arrived_at ?? $now,
                'started_at' => $now,
                // el bloque dura lo que dura el servicio desde que realmente empieza
                'starts_at' => $locked->type === AppointmentType::Queue ? $now : $locked->starts_at,
                'ends_at' => max($now->addMinutes($duration), CarbonImmutable::instance($locked->ends_at)),
            ]);

            return $locked;
        });
    }

    /** "Finalizar": registra el valor cobrado y libera el tiempo. */
    public function finish(Appointment $appointment, int $amount, ?CarbonInterface $now = null): Appointment
    {
        $now = CarbonImmutable::instance($now ?? now());
        if ($amount < 0) {
            throw new BookingRuleException('El valor cobrado no puede ser negativo.');
        }

        return Tx::run(function () use ($appointment, $amount, $now) {
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== AppointmentStatus::InService) {
                throw new BookingRuleException('Este turno no está en atención.');
            }
            $locked->update([
                'status' => AppointmentStatus::Completed,
                'amount_charged' => $amount,
                'finished_at' => $now,
                'ends_at' => $now,
            ]);

            return $locked;
        });
    }

    /** Valor sugerido al finalizar: la suma de los servicios reservados. */
    public function suggestedAmount(Appointment $appointment): int
    {
        return (int) $appointment->services()->sum('price');
    }

    /** "No llegó": solo para citas agendadas cuya tolerancia ya pasó. */
    public function markNoShow(Appointment $appointment, ?CarbonInterface $now = null): Appointment
    {
        $now = CarbonImmutable::instance($now ?? now());
        $tolerance = (int) $this->settings->get('tolerancia_llegada');

        return Tx::run(function () use ($appointment, $now, $tolerance) {
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if ($locked->type !== AppointmentType::Booking || ! in_array($locked->status, [AppointmentStatus::Scheduled, AppointmentStatus::Postponed], true)) {
                throw new BookingRuleException('Solo se puede marcar "no llegó" en una cita agendada.');
            }
            if ($now <= CarbonImmutable::instance($locked->starts_at)->addMinutes($tolerance)) {
                throw new BookingRuleException('Aún está dentro de la tolerancia de llegada.');
            }
            $locked->update(['status' => AppointmentStatus::NoShow]);

            return $locked;
        });
    }

    private function pausedMessage(Barber $barber, CarbonImmutable $now): string
    {
        $c = Contingency::where('barber_id', $barber->id)->where('starts_at', '<=', $now)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))->latest('starts_at')->first();

        return match ($c?->type) {
            ContingencyType::Pause => 'Pausa activa desde las '.$c->starts_at->format('g:i a').'. Al reanudar se corren los turnos.',
            ContingencyType::Postpone => 'Turnos pospuestos hasta las '.$c->ends_at->format('g:i a').'.',
            ContingencyType::CancelDay => 'La jornada está cancelada.',
            default => 'Hay una contingencia activa. No se proponen turnos.',
        };
    }

    /** @return array{kind: string, appointment: Appointment|null, overdue: bool, next_cita: Appointment|null, waiting: int, message: string} */
    private function result(string $kind, ?Appointment $appointment, bool $overdue, string $message, ?Appointment $nextCita = null, int $waiting = 0): array
    {
        return ['kind' => $kind, 'appointment' => $appointment, 'overdue' => $overdue, 'next_cita' => $nextCita, 'waiting' => $waiting, 'message' => $message];
    }

    /** @return Builder<Appointment> */
    private function base(Barber $barber): Builder
    {
        return Appointment::query()->with(['customer', 'services'])->where('barber_id', $barber->id);
    }
}
