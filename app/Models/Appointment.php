<?php

namespace App\Models;

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property AppointmentType $type
 * @property AppointmentOrigin $origin
 * @property int $barber_id
 * @property int $customer_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property AppointmentStatus $status
 * @property string|null $canceled_by
 * @property string|null $cancel_reason
 * @property int|null $amount_charged
 * @property Carbon|null $arrived_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Barber $barber
 * @property-read Customer $customer
 * @property-read Collection<int, AppointmentService> $services
 */
#[Fillable(['type', 'origin', 'barber_id', 'customer_id', 'starts_at', 'ends_at', 'status', 'canceled_by', 'cancel_reason', 'amount_charged', 'arrived_at', 'started_at', 'finished_at'])]
class Appointment extends Model
{
    /** @use HasFactory<AppointmentFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'type' => AppointmentType::class,
            'origin' => AppointmentOrigin::class,
            'status' => AppointmentStatus::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'arrived_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'amount_charged' => 'integer',
        ];
    }

    /** @return BelongsTo<Barber, $this> */
    public function barber(): BelongsTo
    {
        return $this->belongsTo(Barber::class);
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<AppointmentService, $this> */
    public function services(): HasMany
    {
        return $this->hasMany(AppointmentService::class);
    }

    /**
     * @param  Builder<Appointment>  $query
     * @return Builder<Appointment>
     */
    public function scopeOccupying(Builder $query): Builder
    {
        return $query->whereIn('status', array_map(fn ($s) => $s->value, AppointmentStatus::occupying()));
    }

    /**
     * Lo que bloquea la agenda para reservas: las citas reservadas y lo que se
     * está atendiendo ahora (incluida la fila). La fila en espera no bloquea:
     * se reacomoda alrededor de las citas.
     */
    /**
     * @param  Builder<Appointment>  $query
     * @return Builder<Appointment>
     */
    public function scopeBlocking(Builder $query): Builder
    {
        return $query->occupying()->where(fn ($q) => $q
            ->where('type', AppointmentType::Booking->value)
            ->orWhere('status', AppointmentStatus::InService->value));
    }

    /**
     * Personas en espera en la fila del día de $day. La fila es de un solo día:
     * quien quedó en la fila de un día anterior no aparece en la de hoy.
     *
     * @param  Builder<Appointment>  $query
     * @return Builder<Appointment>
     */
    public function scopeQueuedOn(Builder $query, CarbonInterface $day): Builder
    {
        $dayStart = CarbonImmutable::instance($day)->startOfDay();

        return $query
            ->where('type', AppointmentType::Queue->value)
            ->where('status', AppointmentStatus::Queued->value)
            ->where('starts_at', '>=', $dayStart)
            ->where('starts_at', '<', $dayStart->addDay());
    }

    public function durationMinutes(): int
    {
        return (int) $this->starts_at->diffInMinutes($this->ends_at);
    }
}
