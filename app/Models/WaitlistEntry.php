<?php

namespace App\Models;

use App\Enums\WaitlistSlot;
use App\Enums\WaitlistStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    public function offer(): BelongsTo
    {
        return $this->belongsTo(WaitlistOffer::class, 'offer_id');
    }

    /** Inscripciones vivas: esperando o avisadas, y cuyo día no ha terminado. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [WaitlistStatus::Waiting->value, WaitlistStatus::Notified->value])
            ->whereDate('date', '>=', now()->toDateString());
    }
}
