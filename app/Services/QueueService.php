<?php

namespace App\Services;

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\NotificationLog;
use App\Models\Service;
use App\Notifications\Notifier;
use App\Services\Queue\QueueScheduler;
use App\Support\Tx;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Fila de clientes que llegan sin reserva. */
class QueueService
{
    public function __construct(
        private readonly QueueScheduler $scheduler,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Anota a alguien en la fila. Con $barber null se asigna "el primero libre":
     * el barbero que lo atendería antes (empate: menor id).
     *
     * @param  array{name: string, phone?: string|null}  $customer
     * @param  list<int>  $serviceIds
     *
     * @throws BookingRuleException
     */
    public function join(array $customer, array $serviceIds, ?Barber $barber = null, ?CarbonInterface $now = null): Appointment
    {
        $now = CarbonImmutable::instance($now ?? now());
        $services = Service::active()->whereIn('id', $serviceIds)->get();
        if ($services->isEmpty() || $services->count() !== count(array_unique($serviceIds))) {
            throw new BookingRuleException('Elige al menos un servicio válido.');
        }
        $duration = (int) $services->sum('duration_minutes');

        $entry = Tx::run(function () use ($customer, $services, $duration, $barber, $now) {
            $candidates = $barber
                ? Barber::active()->whereKey($barber->id)->lockForUpdate()->get()
                : Barber::active()->orderBy('id')->lockForUpdate()->get();

            $best = null;
            foreach ($candidates as $b) {
                $slot = $this->scheduler->plan($b, $now, $duration)['candidate'];
                if ($slot && ($best === null || $slot['start'] < $best['slot']['start'])) {
                    $best = ['barber' => $b, 'slot' => $slot];
                }
            }
            if (! $best) {
                throw new BookingRuleException($barber
                    ? 'No alcanza a atenderse hoy con ese barbero.'
                    : 'No alcanza a atenderse hoy: ningún barbero tiene tiempo antes del cierre.');
            }

            $phone = Customer::normalizePhone($customer['phone'] ?? null);
            $model = $phone ? Customer::firstOrNew(['phone' => $phone]) : new Customer;
            $model->name = $customer['name'];
            $model->phone = $phone;
            $model->save();

            $appointment = Appointment::create([
                'type' => AppointmentType::Queue,
                'origin' => AppointmentOrigin::Local,
                'barber_id' => $best['barber']->id,
                'customer_id' => $model->id,
                'starts_at' => $best['slot']['start'],
                'ends_at' => $best['slot']['end'],
                'status' => AppointmentStatus::Queued,
            ]);
            foreach ($services as $s) {
                $appointment->services()->create(['service_id' => $s->id, 'name' => $s->name, 'duration_minutes' => $s->duration_minutes, 'price' => $s->price]);
            }

            return $appointment->load('customer', 'barber', 'services');
        });

        $info = $this->entries($entry->barber, $now)->firstWhere('appointment.id', $entry->id);
        $this->notifier->send(
            'fila_anotado',
            $entry->customer->phone,
            "Hola {$entry->customer->name}, quedaste en la fila de ".config('app.name').". Puesto {$info['position']}, hora estimada: {$info['start']->format('g:i a')}. Te avisamos cuando se acerque tu turno.",
            $entry,
            [$entry->customer->name, (string) $info['position'], $info['start']->format('g:i a')],
        );

        return $entry;
    }

    /**
     * Fila de un barbero con puesto y hora estimada.
     *
     * @return Collection<int, array{position: int, appointment: Appointment, start: CarbonImmutable, end: CarbonImmutable, fits_today: bool}>
     */
    public function entries(Barber $barber, ?CarbonInterface $now = null): Collection
    {
        $now = CarbonImmutable::instance($now ?? now());
        $plan = $this->scheduler->plan($barber, $now);

        return Appointment::query()
            ->with(['customer', 'services'])
            ->where('barber_id', $barber->id)
            ->queuedOn($now)
            ->orderBy('id')
            ->get()
            ->values()
            ->map(fn (Appointment $a, int $i) => [
                'position' => $i + 1,
                'appointment' => $a,
                'start' => $plan['slots'][$a->id]['start'] ?? CarbonImmutable::instance($a->starts_at),
                'end' => $plan['slots'][$a->id]['end'] ?? CarbonImmutable::instance($a->ends_at),
                'fits_today' => isset($plan['slots'][$a->id]),
            ]);
    }

    /**
     * Cierra la fila de los días anteriores: quien seguía en espera queda
     * cancelado por el sistema, sin mensaje. Corre poco después de medianoche.
     */
    public function closePastDays(?CarbonInterface $now = null): int
    {
        $today = CarbonImmutable::instance($now ?? now())->startOfDay();

        return Appointment::query()
            ->where('type', AppointmentType::Queue->value)
            ->where('status', AppointmentStatus::Queued->value)
            ->where('starts_at', '<', $today)
            ->update([
                'status' => AppointmentStatus::Canceled->value,
                'canceled_by' => 'sistema',
                'cancel_reason' => 'La fila se cerró al final del día',
            ]);
    }

    /**
     * Avisa a quienes dejaron teléfono cuando faltan $minutes o menos para su turno
     * (una sola vez por persona). Devuelve cuántos avisos se enviaron.
     */
    public function notifyUpcoming(?CarbonInterface $now = null, int $minutes = 10): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $sent = 0;

        foreach (Barber::active()->get() as $barber) {
            foreach ($this->entries($barber, $now) as $e) {
                $a = $e['appointment'];
                if (! $a->customer->phone || ! $e['fits_today'] || $e['start'] > $now->addMinutes($minutes)) {
                    continue;
                }
                $already = NotificationLog::where('appointment_id', $a->id)->where('type', 'fila_turno_cerca')->exists();
                if ($already) {
                    continue;
                }
                $this->notifier->send(
                    'fila_turno_cerca',
                    $a->customer->phone,
                    "Hola {$a->customer->name}, tu turno en ".config('app.name')." es en unos {$minutes} minutos (aprox. {$e['start']->format('g:i a')}). Ve acercándote.",
                    $a,
                    [$a->customer->name, (string) $minutes, $e['start']->format('g:i a')],
                );
                $sent++;
            }
        }

        return $sent;
    }
}
