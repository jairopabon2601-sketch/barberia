<?php

namespace App\Models;

use App\Enums\WaitlistSlot;
use App\Enums\WaitlistStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'phone', 'date', 'slot', 'service_ids', 'duration_minutes', 'status', 'appointment_id'])]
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
        ];
    }

    /** Inscripciones vivas: esperando o avisadas, y cuyo día no ha terminado. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', [WaitlistStatus::Waiting->value, WaitlistStatus::Notified->value])
            ->whereDate('date', '>=', now()->toDateString());
    }
}
