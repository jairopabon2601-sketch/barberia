<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Exceptions\BookingRuleException;
use App\Exceptions\SlotUnavailableException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Services\Availability\AvailabilityService;
use App\Support\Tx;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Cambios y cancelaciones iniciadas por el cliente (con su límite de tiempo). */
class AppointmentManager
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly SettingsService $settings,
        private readonly BookingNotifier $notifier,
        private readonly WaitlistService $waitlist,
    ) {}

    /** ¿Todavía puede el cliente cambiar o cancelar esta cita? */
    public function customerCanChange(Appointment $appointment, ?CarbonInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? now());
        $limit = $this->settings->get('limite_cambio_cliente');

        // Un turno pospuesto por el barbero se puede cambiar sin límite de tiempo.
        if ($appointment->status === AppointmentStatus::Postponed) {
            return $now <= CarbonImmutable::instance($appointment->ends_at);
        }

        return $appointment->status === AppointmentStatus::Scheduled
            && $now <= CarbonImmutable::instance($appointment->starts_at)->subMinutes($limit);
    }

    public function cancelByCustomer(Appointment $appointment, ?CarbonInterface $now = null): Appointment
    {
        $canceled = Tx::run(function () use ($appointment, $now) {
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $this->assertCanChange($locked, $now);

            $locked->update(['status' => AppointmentStatus::Canceled, 'canceled_by' => 'cliente', 'cancel_reason' => null]);

            return $locked;
        });

        $this->waitlist->offerFreedSlot($canceled->starts_at, $now);

        return $canceled;
    }

    /**
     * Mueve la cita a otra hora (misma duración) con el mismo bloqueo y
     * validación que una reserva nueva; el barbero puede cambiar.
     */
    public function reschedule(Appointment $appointment, CarbonInterface $newStart, ?CarbonInterface $now = null): Appointment
    {
        $newStart = CarbonImmutable::instance($newStart);

        $oldStart = null;
        $result = Tx::run(function () use ($appointment, $newStart, $now, &$oldStart) {
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $this->assertCanChange($locked, $now);
            $oldStart = CarbonImmutable::instance($locked->starts_at);
            $duration = $locked->durationMinutes();

            $barber = $this->availability->pickBarber($newStart, $duration, $now, lock: true, ignoreAppointmentId: $locked->id);
            if (! $barber) {
                throw new SlotUnavailableException;
            }

            $locked->update([
                'barber_id' => $barber->id,
                'starts_at' => $newStart,
                'ends_at' => $newStart->addMinutes($duration),
                'status' => AppointmentStatus::Scheduled,
            ]);

            return $locked;
        });

        $this->notifier->rescheduled($result);
        $this->waitlist->offerFreedSlot($oldStart, $now);

        return $result;
    }

    /**
     * "Liberar cupo": el barbero cancela una cita o a alguien de la fila, con
     * motivo opcional y opción de avisar al cliente.
     */
    public function cancelByBarber(Appointment $appointment, ?string $reason = null, bool $notifyCustomer = false): Appointment
    {
        $canceled = Tx::run(function () use ($appointment, $reason) {
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [AppointmentStatus::Scheduled, AppointmentStatus::Postponed, AppointmentStatus::Queued], true)) {
                throw new BookingRuleException('Este turno ya no se puede cancelar.');
            }
            $locked->update([
                'status' => AppointmentStatus::Canceled,
                'canceled_by' => 'barbero',
                'cancel_reason' => filled($reason) ? mb_substr(trim($reason), 0, 255) : null,
            ]);

            return $locked;
        });

        if ($notifyCustomer) {
            $this->notifier->canceled($canceled);
        }
        $this->waitlist->offerFreedSlot($canceled->starts_at);

        return $canceled;
    }

    /**
     * Horas a las que el barbero puede mover esta reserva en una fecha (con el mismo barbero).
     *
     * @return Collection<int, CarbonImmutable>
     */
    public function moveOptions(Appointment $appointment, CarbonInterface $date, ?CarbonInterface $now = null): Collection
    {
        return $this->availability->slotsForBarber($appointment->barber, $date, $appointment->durationMinutes(), $now, $appointment->id, staff: true);
    }

    /**
     * El barbero (o el administrador) mueve una reserva a otra hora, con el MISMO barbero y las
     * mismas reglas que una reserva nueva (cruces, hueco libre mínimo, horario, contingencias),
     * sin la anticipación del cliente. La hora anterior queda libre y se ofrece a la lista de espera.
     *
     * @throws SlotUnavailableException
     */
    public function moveByBarber(Appointment $appointment, CarbonInterface $newStart, bool $notifyCustomer = true, ?CarbonInterface $now = null): Appointment
    {
        $newStart = CarbonImmutable::instance($newStart);
        $now = CarbonImmutable::instance($now ?? now());
        $oldStart = null;

        $moved = Tx::run(function () use ($appointment, $newStart, $now, &$oldStart) {
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if (! in_array($locked->status, [AppointmentStatus::Scheduled, AppointmentStatus::Postponed], true) || $locked->type !== AppointmentType::Booking) {
                throw new BookingRuleException('Solo se pueden mover reservas agendadas.');
            }
            $barber = Barber::whereKey($locked->barber_id)->lockForUpdate()->firstOrFail();
            $duration = $locked->durationMinutes();

            if (! $this->availability->isSlotValid($barber, $newStart, $duration, $now, lock: true, ignoreAppointmentId: $locked->id, staff: true)) {
                throw new SlotUnavailableException('Esa hora no está disponible para este barbero. Elige otra.');
            }

            $oldStart = CarbonImmutable::instance($locked->starts_at);
            $locked->update(['starts_at' => $newStart, 'ends_at' => $newStart->addMinutes($duration), 'status' => AppointmentStatus::Scheduled]);

            return $locked;
        });

        if ($notifyCustomer) {
            $this->notifier->rescheduled($moved);
        }
        $this->waitlist->offerFreedSlot($oldStart, $now);

        return $moved;
    }

    /** El cliente acepta la nueva hora que le propuso el barbero. */
    public function confirmPostponed(Appointment $appointment, ?CarbonInterface $now = null): Appointment
    {
        return Tx::run(function () use ($appointment, $now) {
            $locked = Appointment::whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== AppointmentStatus::Postponed) {
                throw new BookingRuleException('Este turno no está pendiente de confirmación.');
            }
            if (CarbonImmutable::instance($now ?? now()) > CarbonImmutable::instance($locked->ends_at)) {
                throw new BookingRuleException('La hora propuesta ya pasó. Elige otra.');
            }
            $locked->update(['status' => AppointmentStatus::Scheduled]);

            return $locked;
        });
    }

    /**
     * Reprograma una cita cancelada por el barbero (contingencia o cupo liberado):
     * crea una cita nueva con los mismos servicios y el mismo cliente.
     */
    public function rebook(Appointment $canceled, CarbonInterface $newStart, ?CarbonInterface $now = null): Appointment
    {
        if ($canceled->status !== AppointmentStatus::Canceled || $canceled->canceled_by !== 'barbero') {
            throw new BookingRuleException('Este turno no se puede reprogramar.');
        }
        $canceled->loadMissing('customer', 'services');

        return app(AppointmentBooker::class)->book(
            ['name' => $canceled->customer->name, 'phone' => $canceled->customer->phone],
            array_values(array_map('intval', $canceled->services->pluck('service_id')->all())),
            $newStart,
            now: $now,
        );
    }

    private function assertCanChange(Appointment $appointment, ?CarbonInterface $now): void
    {
        if (! in_array($appointment->status, [AppointmentStatus::Scheduled, AppointmentStatus::Postponed], true)) {
            throw new BookingRuleException('Esta cita ya no se puede modificar.');
        }
        if (! $this->customerCanChange($appointment, $now)) {
            $hours = $this->settings->get('limite_cambio_cliente') / 60;
            $texto = $hours >= 1 ? rtrim(rtrim(number_format($hours, 1, ',', ''), '0'), ',').' h' : $this->settings->get('limite_cambio_cliente').' min';
            throw new BookingRuleException("Ya no puedes cambiar ni cancelar por la web: faltan menos de {$texto} para tu cita. Comunícate con la barbería.");
        }
    }
}
