<?php

namespace App\Models;

use App\Enums\WaitlistSlot;
use App\Enums\WaitlistStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $name
 * @property string $phone
 * @property Carbon $date
 * @property WaitlistSlot $slot
 * @property array<int, int> $service_ids
 * @property int $duration_minutes
 * @property WaitlistStatus $status
 * @property int|null $appointment_id
 * @property int|null $offer_id
 * @property Carbon|null $notified_at
 * @property Carbon|null $created_at
 * @property-read WaitlistOffer|null $offer
 */
#[Fillable(['name', 'phone', 'date', 'slot', 'service_ids', 'duration_minutes', 'status', 'appointment_id', 'offer_id', 'notified_at'])]
class WaitlistEntry extends Model
{
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'slot' => WaitlistSlot::class,
            'status' => WaitlistStatus::class,
            'service_ids' => 'array',
            'duration_minutes' => 'integer',
            'notified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<WaitlistOffer, $this> */
    public function offer(): BelongsTo
    {
        return $this->belongsTo(WaitlistOffer::class, 'offer_id');
    }

    /** Inscripciones vivas: esperando o avisadas, y cuyo día no ha terminado. */
    /**
     * @param  Builder<WaitlistEntry>  $query
     * @return Builder<WaitlistEntry>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [WaitlistStatus::Waiting->value, WaitlistStatus::Notified->value])
            ->whereDate('date', '>=', now()->toDateString());
    }
}
