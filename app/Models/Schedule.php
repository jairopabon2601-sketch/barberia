<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $barber_id
 * @property int $weekday
 * @property string $start_time
 * @property string $end_time
 * @property-read Barber|null $barber
 */
#[Fillable(['barber_id', 'weekday', 'start_time', 'end_time'])]
class Schedule extends Model
{
    /** @return BelongsTo<Barber, $this> */
    public function barber(): BelongsTo
    {
        return $this->belongsTo(Barber::class);
    }
}
