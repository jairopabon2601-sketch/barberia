<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $barber_id
 * @property Carbon $starts_at
 * @property Carbon $ends_at
 * @property bool $is_automatic
 * @property Carbon|null $closed_at
 * @property-read Barber $barber
 */
#[Fillable(['barber_id', 'starts_at', 'ends_at', 'is_automatic', 'closed_at'])]
class GapOpening extends Model
{
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'closed_at' => 'datetime', 'is_automatic' => 'boolean'];
    }

    /** @return BelongsTo<Barber, $this> */
    public function barber(): BelongsTo
    {
        return $this->belongsTo(Barber::class);
    }

    /**
     * @param  Builder<GapOpening>  $query
     * @return Builder<GapOpening>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('closed_at');
    }
}
