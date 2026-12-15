<?php

namespace App\Services;

use App\Enums\WaitlistSlot;
use App\Enums\WaitlistStatus;
use App\Exceptions\BookingRuleException;
use App\Exceptions\SlotUnavailableException;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Service;
use App\Models\WaitlistEntry;
use App\Models\WaitlistOffer;
use App\Notifications\Notifier;
use App\Services\Availability\AvailabilityService;
use App\Support\Tx;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\URL;

/** Lista de espera por día sin horas. Las inscripciones vencen al final de su día. */
class WaitlistService
{
    public function __construct(
        private readonly AvailabilityService $availability,
        private readonly SettingsService $settings,
        private readonly Notifier $notifier,
    ) {}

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

    // ------------------------------------------------------------------
    // Cupos liberados
    // ------------------------------------------------------------------

    /**
     * Se liberó (o se abrió) un cupo que empieza en $start: avisa a las primeras
     * avisos_por_cupo personas compatibles de la lista de espera de ese día, con un
     * enlace firmado. El primero que confirme se queda con el turno.
     */
    public function offerFreedSlot(CarbonInterface $start, ?CarbonInterface $now = null): ?WaitlistOffer
    {
        $start = CarbonImmutable::instance($start);
        $now = CarbonImmutable::instance($now ?? now());
        $limit = (int) $this->settings->get('avisos_por_cupo');

        if (WaitlistOffer::where('slot_starts_at', $start)->where('status', 'abierta')->exists()) {
            return null; // ya hay una oferta abierta para este cupo
        }

        $candidates = WaitlistEntry::query()
            ->active()
            ->where('status', WaitlistStatus::Waiting->value)
            ->whereDate('date', $start->toDateString())
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->filter(fn (WaitlistEntry $e) => $e->slot->matches($start)
                && $this->availability->pickBarber($start, $e->duration_minutes, $now) !== null)
            ->take($limit)
            ->values();

        if ($candidates->isEmpty()) {
            return null;
        }

        $offer = Tx::run(function () use ($start, $candidates, $now) {
            $offer = WaitlistOffer::create(['slot_starts_at' => $start, 'status' => 'abierta']);
            WaitlistEntry::whereIn('id', $candidates->pluck('id'))->update([
                'status' => WaitlistStatus::Notified->value, 'offer_id' => $offer->id, 'notified_at' => $now,
            ]);

            return $offer;
        });

        foreach ($candidates as $entry) {
            $this->notifier->send(
                'espera_oferta',
                $entry->phone,
                "Hola {$entry->name}, se liberó un cupo en ".config('app.name').': '.$this->when($start).'. El primero que confirme se queda con el turno: '.$this->claimUrl($entry),
                null,
                [$entry->name, $this->when($start), $this->claimUrl($entry)],
            );
        }

        return $offer;
    }

    /**
     * El cliente confirma el cupo ofrecido. Bloquea la oferta: solo el primero lo toma.
     *
     * @throws BookingRuleException
     */
    public function claim(WaitlistEntry $entry, ?CarbonInterface $now = null): Appointment
    {
        $now = CarbonImmutable::instance($now ?? now());
        $others = collect();
        $slotStart = null;

        try {
            $appointment = Tx::run(function () use ($entry, $now, &$others, &$slotStart) {
                $offerId = WaitlistEntry::whereKey($entry->id)->value('offer_id');
                $offer = $offerId ? WaitlistOffer::whereKey($offerId)->lockForUpdate()->first() : null;
                $fresh = WaitlistEntry::whereKey($entry->id)->lockForUpdate()->firstOrFail();

                if ($fresh->status === WaitlistStatus::Fulfilled) {
                    throw new BookingRuleException('Ya tomaste este turno.');
                }
                if (! $offer) {
                    throw new BookingRuleException('Esta oferta ya no está disponible.');
                }
                $slotStart = CarbonImmutable::instance($offer->slot_starts_at);
                if ($offer->status === 'tomada') {
                    throw new BookingRuleException('Ese cupo ya fue tomado por otra persona.');
                }
                if ($offer->status !== 'abierta' || CarbonImmutable::instance($offer->slot_starts_at) <= $now) {
                    throw new BookingRuleException('Esta oferta venció.');
                }

                try {
                    $appointment = app(AppointmentBooker::class)->book(
                        ['name' => $fresh->name, 'phone' => $fresh->phone],
                        array_values($fresh->service_ids),
                        CarbonImmutable::instance($offer->slot_starts_at),
                        now: $now,
                    );
                } catch (SlotUnavailableException) {
                    throw new BookingRuleException('Ese cupo ya no está disponible.');
                }

                $offer->update(['status' => 'tomada', 'taken_entry_id' => $fresh->id]);
                $fresh->update(['status' => WaitlistStatus::Fulfilled, 'appointment_id' => $appointment->id]);

                $others = WaitlistEntry::where('offer_id', $offer->id)->whereKeyNot($fresh->id)
                    ->where('status', WaitlistStatus::Notified->value)->get();
                WaitlistEntry::whereIn('id', $others->pluck('id'))->update(['status' => WaitlistStatus::Waiting->value]);

                return $appointment;
            });
        } catch (BookingRuleException $e) {
            if ($e->getMessage() === 'Ese cupo ya no está disponible.') {
                $this->expireOffer(WaitlistEntry::whereKey($entry->id)->value('offer_id'));
            }
            throw $e;
        }

        foreach ($others as $other) {
            $this->notifier->send(
                'espera_tomado',
                $other->phone,
                "Hola {$other->name}, el cupo de ".$this->when($slotStart).' ya fue tomado. Seguimos atentos: si se libera otro, te avisamos.',
                null,
                [$other->name, $this->when($slotStart)],
            );
        }

        return $appointment;
    }

    /** Vence las ofertas cuya hora ya pasó y devuelve a la espera a quienes no respondieron. */
    public function expireOffers(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $ids = WaitlistOffer::where('status', 'abierta')->where('slot_starts_at', '<=', $now)->pluck('id');
        foreach ($ids as $id) {
            $this->expireOffer($id);
        }

        return $ids->count();
    }

    public function claimUrl(WaitlistEntry $entry): string
    {
        return URL::temporarySignedRoute('waitlist.claim', $entry->date->copy()->endOfDay()->addDay(), ['entry' => $entry->id]);
    }

    private function expireOffer(?int $offerId): void
    {
        if (! $offerId) {
            return;
        }
        WaitlistOffer::whereKey($offerId)->where('status', 'abierta')->update(['status' => 'vencida']);
        WaitlistEntry::where('offer_id', $offerId)->where('status', WaitlistStatus::Notified->value)->update(['status' => WaitlistStatus::Waiting->value]);
    }

    private function when(CarbonImmutable $start): string
    {
        return $start->translatedFormat('l j \d\e F \a \l\a\s g:i a');
    }
}
