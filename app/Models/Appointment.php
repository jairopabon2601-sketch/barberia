<?php

namespace App\Models;

use App\Enums\AppointmentOrigin;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['type', 'origin', 'barber_id', 'customer_id', 'starts_at', 'ends_at', 'status', 'canceled_by', 'cancel_reason', 'amount_charged', 'arrived_at', 'finished_at'])]
class Appointment extends Model
{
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
            'finished_at' => 'datetime',
            'amount_charged' => 'integer',
        ];
    }

    public function barber(): BelongsTo
    {
        return $this->belongsTo(Barber::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(AppointmentService::class);
    }

    public function scopeOccupying(Builder $query): Builder
    {
        return $query->whereIn('status', array_map(fn ($s) => $s->value, AppointmentStatus::occupying()));
    }

    public function durationMinutes(): int
    {
        return (int) $this->starts_at->diffInMinutes($this->ends_at);
    }
}
