<?php

namespace App\Models;

use App\Enums\ContingencyType;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $barber_id
 * @property ContingencyType $type
 * @property string|null $reason
 * @property Carbon $starts_at
 * @property Carbon|null $ends_at
 * @property-read Barber $barber
 */
#[Fillable(['barber_id', 'type', 'reason', 'starts_at', 'ends_at'])]
class Contingency extends Model
{
    protected function casts(): array
    {
        return ['type' => ContingencyType::class, 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    /** @return BelongsTo<Barber, $this> */
    public function barber(): BelongsTo
    {
        return $this->belongsTo(Barber::class);
    }

    /**
     * Fin real de la contingencia. Una pausa que nadie reanudó (sin hora de fin)
     * dura como máximo hasta el final del día en que empezó: nunca bloquea los
     * días siguientes.
     */
    public function effectiveEnd(): CarbonImmutable
    {
        return $this->ends_at
            ? CarbonImmutable::instance($this->ends_at)
            : CarbonImmutable::instance($this->starts_at)->startOfDay()->addDay();
    }

    /**
     * Contingencias que se cruzan con [$from, $to). Una sin hora de fin solo
     * cuenta si empezó el mismo día de $from o después (ver effectiveEnd).
     *
     * @param  Builder<Contingency>  $query
     * @return Builder<Contingency>
     */
    public function scopeOverlapping(Builder $query, CarbonInterface $from, ?CarbonInterface $to = null): Builder
    {
        $dayStart = CarbonImmutable::instance($from)->startOfDay();

        return $query
            ->when($to, fn ($q) => $q->where('starts_at', '<', $to))
            ->where(fn ($q) => $q
                ->where('ends_at', '>', $from)
                ->orWhere(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>=', $dayStart)));
    }

    /**
     * Contingencias vigentes en el instante $now.
     *
     * @param  Builder<Contingency>  $query
     * @return Builder<Contingency>
     */
    public function scopeActiveAt(Builder $query, CarbonInterface $now): Builder
    {
        return $query->where('starts_at', '<=', $now)->overlapping($now);
    }
}
