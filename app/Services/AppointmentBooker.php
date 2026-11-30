<?php

namespace App\Services;

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Exceptions\ActiveAppointmentLimitException;
use App\Exceptions\SlotUnavailableException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Customer;
use App\Models\Service;
use App\Services\Availability\AvailabilityService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Crea citas reservadas. La creación corre en una transacción que primero
 * bloquea (FOR UPDATE) a los barberos candidatos y sus citas del día, y recién
 * entonces vuelve a validar la hora: dos reservas simultáneas de la misma hora
 * se serializan y la segunda falla con SlotUnavailableException.
 */
class AppointmentBooker
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly SettingsService $settings,
        private readonly BookingNotifier $notifier,
    ) {}

    /**
     * @param  array{name: string, phone?: string|null}  $customer
     * @param  list<int>  $serviceIds
     * @param  Barber|null  $barber  null = asignar automáticamente
     *
     * @throws SlotUnavailableException
     */
    public function book(
        array $customer,
        array $serviceIds,
        CarbonInterface $start,
        AppointmentOrigin $origin = AppointmentOrigin::Web,
        ?Barber $barber = null,
        ?CarbonInterface $now = null,
    ): Appointment {
        $services = Service::active()->whereIn('id', $serviceIds)->get();
        if ($services->isEmpty() || $services->count() !== count(array_unique($serviceIds))) {
            throw new InvalidArgumentException('Servicios no válidos o inactivos.');
        }
        $duration = (int) $services->sum('duration_minutes');
        $start = CarbonImmutable::instance($start);

        // READ COMMITTED: tras bloquear, toda lectura ve lo último confirmado (evita el error 1020
        // de MariaDB al mezclar lecturas con snapshot y lecturas con bloqueo).
        if (DB::transactionLevel() === 0) {
            DB::statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        $appointment = DB::transaction(function () use ($customer, $services, $duration, $start, $origin, $barber, $now) {
            $chosen = $barber
                ? $this->lockedValid($barber, $start, $duration, $now)
                : $this->availability->pickBarber($start, $duration, $now, lock: true);

            if (! $chosen) {
                throw new SlotUnavailableException;
            }

            $phone = Customer::normalizePhone($customer['phone'] ?? null);
            $model = $phone ? Customer::firstOrNew(['phone' => $phone]) : new Customer;
            $model->name = $customer['name'];
            $model->phone = $phone;
            $model->save();

            if ($origin === AppointmentOrigin::Web && $phone) {
                $this->assertUnderPhoneLimit($model, $now);
            }

            $appointment = Appointment::create([
                'type' => AppointmentType::Booking,
                'origin' => $origin,
                'barber_id' => $chosen->id,
                'customer_id' => $model->id,
                'starts_at' => $start,
                'ends_at' => $start->addMinutes($duration),
                'status' => AppointmentStatus::Scheduled,
            ]);

            foreach ($services as $service) {
                $appointment->services()->create([
                    'service_id' => $service->id,
                    'name' => $service->name,
                    'duration_minutes' => $service->duration_minutes,
                    'price' => $service->price,
                ]);
            }

            return $appointment->load('services', 'barber', 'customer');
        });

        $this->notifier->confirmed($appointment);

        return $appointment;
    }

    /** citas_activas_por_telefono: citas futuras agendadas del mismo cliente (con su fila bloqueada). */
    private function assertUnderPhoneLimit(Customer $customer, ?CarbonInterface $now): void
    {
        Customer::whereKey($customer->id)->lockForUpdate()->first();

        $limit = (int) $this->settings->get('citas_activas_por_telefono');
        $active = Appointment::where('customer_id', $customer->id)
            ->where('status', AppointmentStatus::Scheduled->value)
            ->where('starts_at', '>=', CarbonImmutable::instance($now ?? now()))
            ->count();

        if ($active >= $limit) {
            throw new ActiveAppointmentLimitException($limit);
        }
    }

    private function lockedValid(Barber $barber, CarbonImmutable $start, int $duration, ?CarbonInterface $now): ?Barber
    {
        $locked = Barber::active()->whereKey($barber->id)->lockForUpdate()->first();

        return $locked && $this->availability->isSlotValid($locked, $start, $duration, $now, lock: true) ? $locked : null;
    }
}
