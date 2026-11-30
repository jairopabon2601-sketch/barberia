<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['barber_id', 'weekday', 'start_time', 'end_time'])]
class Schedule extends Model
{
    public function barber(): BelongsTo
    {
        return $this->belongsTo(Barber::class);
    }
}
