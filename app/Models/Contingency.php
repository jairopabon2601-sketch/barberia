<?php

namespace App\Models;

use App\Enums\ContingencyType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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
}
