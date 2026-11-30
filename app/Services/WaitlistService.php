<?php

namespace App\Services;

use App\Enums\WaitlistSlot;
use App\Enums\WaitlistStatus;
use App\Exceptions\BookingRuleException;
use App\Models\Customer;
use App\Models\Service;
use App\Models\WaitlistEntry;
use App\Services\Availability\AvailabilityService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Lista de espera por día sin horas. Las inscripciones vencen al final de su día. */
class WaitlistService
{
    public function __construct(private readonly AvailabilityService $availability) {}

    /**
     * @param  array{name: string, phone: string}  $customer
     * @param  list<int>  $serviceIds
     *
     * @throws BookingRuleException
     */
    public function join(array $customer, array $serviceIds, CarbonInterface $date, WaitlistSlot $slot, ?CarbonInterface $now = null): WaitlistEntry
    {
        $now = CarbonImmutable::instance($now ?? now());
        $date = CarbonImmutable::instance($date)->startOfDay();

        $services = Service::active()->whereIn('id', $serviceIds)->get();
        if ($services->isEmpty() || $services->count() !== count(array_unique($serviceIds))) {
            throw new BookingRuleException('Elige al menos un servicio válido.');
        }

        if (! $this->availability->openDays($now)->contains(fn ($d) => $d->isSameDay($date))) {
            throw new BookingRuleException('Ese día no se puede reservar.');
        }

        $duration = (int) $services->sum('duration_minutes');
        if ($this->availability->slotsForDate($date, $duration, $now)->isNotEmpty()) {
            throw new BookingRuleException('Ese día sí tiene horas disponibles: puedes reservar directamente.');
        }

        $phone = Customer::normalizePhone($customer['phone']);
        $exists = WaitlistEntry::active()->where('phone', $phone)->whereDate('date', $date)->exists();
        if ($exists) {
            throw new BookingRuleException('Ya estás en la lista de espera para ese día.');
        }

        return WaitlistEntry::create([
            'name' => $customer['name'],
            'phone' => $phone,
            'date' => $date->toDateString(),
            'slot' => $slot,
            'service_ids' => array_values(array_unique($serviceIds)),
            'duration_minutes' => $duration,
            'status' => WaitlistStatus::Waiting,
        ]);
    }

    /** Marca como vencidas las inscripciones de días ya terminados. Devuelve cuántas. */
    public function expire(?CarbonInterface $now = null): int
    {
        $today = CarbonImmutable::instance($now ?? now())->toDateString();

        return WaitlistEntry::query()
            ->whereIn('status', [WaitlistStatus::Waiting->value, WaitlistStatus::Notified->value])
            ->whereDate('date', '<', $today)
            ->update(['status' => WaitlistStatus::Expired->value]);
    }
}
