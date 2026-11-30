<?php

namespace App\Http\Resources;

use App\Models\Appointment;
use App\Models\Barber;
use App\Models\Contingency;
use App\Models\GapOpening;
use App\Models\Service;
use App\Models\WaitlistEntry;
use Carbon\CarbonInterface;

/** Forma JSON de los datos de la API v1 (fechas en ISO 8601 con la zona del negocio). */
class Presenter
{
    public static function date(?CarbonInterface $d): ?string
    {
        return $d?->toIso8601String();
    }

    /** @return array<string, mixed> */
    public static function service(Service $s): array
    {
        return ['id' => $s->id, 'name' => $s->name, 'duration_minutes' => $s->duration_minutes, 'price' => $s->price, 'is_active' => $s->is_active];
    }

    /** @return array<string, mixed> */
    public static function barber(Barber $b): array
    {
        return ['id' => $b->id, 'name' => $b->name, 'is_active' => $b->is_active, 'email' => $b->user?->email, 'has_own_schedule' => $b->hasOwnSchedule()];
    }

    /** @return array<string, mixed> */
    public static function appointment(Appointment $a, bool $withCustomer = true): array
    {
        $a->loadMissing('services', 'barber', 'customer');

        return [
            'id' => $a->id,
            'type' => $a->type->value,
            'origin' => $a->origin->value,
            'status' => $a->status->value,
            'starts_at' => self::date($a->starts_at),
            'ends_at' => self::date($a->ends_at),
            'barber' => ['id' => $a->barber->id, 'name' => $a->barber->name],
            'customer' => $withCustomer ? ['name' => $a->customer->name, 'phone' => $a->customer->phone] : null,
            'services' => $a->services->map(fn ($s) => ['service_id' => $s->service_id, 'name' => $s->name, 'duration_minutes' => $s->duration_minutes, 'price' => $s->price])->all(),
            'duration_minutes' => $a->durationMinutes(),
            'total' => (int) $a->services->sum('price'),
            'amount_charged' => $a->amount_charged,
            'canceled_by' => $a->canceled_by,
            'cancel_reason' => $a->cancel_reason,
            'arrived_at' => self::date($a->arrived_at),
            'finished_at' => self::date($a->finished_at),
        ];
    }

    /**
     * @param  array{position: int, appointment: Appointment, start: CarbonInterface, end: CarbonInterface, fits_today: bool}  $e
     * @return array<string, mixed>
     */
    public static function queueEntry(array $e): array
    {
        return [
            'position' => $e['position'],
            'estimated_start' => self::date($e['start']),
            'estimated_end' => self::date($e['end']),
            'fits_today' => $e['fits_today'],
            'appointment' => self::appointment($e['appointment']),
        ];
    }

    /**
     * @param  array{start: CarbonInterface, end: CarbonInterface, minutes: int, opening: GapOpening|null}  $g
     * @return array<string, mixed>
     */
    public static function gap(array $g): array
    {
        return [
            'starts_at' => self::date($g['start']),
            'ends_at' => self::date($g['end']),
            'minutes' => $g['minutes'],
            'opening_id' => $g['opening']?->id,
            'is_open' => (bool) $g['opening'],
            'is_automatic' => (bool) $g['opening']?->is_automatic,
        ];
    }

    /** @return array<string, mixed> */
    public static function opening(GapOpening $o): array
    {
        return ['id' => $o->id, 'barber_id' => $o->barber_id, 'starts_at' => self::date($o->starts_at), 'ends_at' => self::date($o->ends_at), 'is_automatic' => $o->is_automatic, 'closed_at' => self::date($o->closed_at)];
    }

    /** @return array<string, mixed>|null */
    public static function contingency(?Contingency $c): ?array
    {
        return $c ? ['id' => $c->id, 'type' => $c->type->value, 'reason' => $c->reason, 'barber_id' => $c->barber_id, 'starts_at' => self::date($c->starts_at), 'ends_at' => self::date($c->ends_at)] : null;
    }

    /** @return array<string, mixed> */
    public static function waitlist(WaitlistEntry $e): array
    {
        return ['id' => $e->id, 'name' => $e->name, 'date' => $e->date->toDateString(), 'slot' => $e->slot->value, 'status' => $e->status->value, 'duration_minutes' => $e->duration_minutes];
    }

    /**
     * @param  array{kind: string, appointment: Appointment|null, overdue: bool, next_cita: Appointment|null, waiting: int, message: string}  $n
     * @return array<string, mixed>
     */
    public static function next(array $n): array
    {
        return [
            'kind' => $n['kind'],
            'message' => $n['message'],
            'overdue' => $n['overdue'],
            'waiting' => $n['waiting'],
            'appointment' => $n['appointment'] ? self::appointment($n['appointment']) : null,
            'next_cita' => $n['next_cita'] ? self::appointment($n['next_cita']) : null,
        ];
    }
}
