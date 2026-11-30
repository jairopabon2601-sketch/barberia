<?php

namespace App\Models;

use App\Enums\ContingencyType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['barber_id', 'type', 'reason', 'starts_at', 'ends_at'])]
class Contingency extends Model
{
    protected function casts(): array
    {
        return ['type' => ContingencyType::class, 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
    }

    public function barber(): BelongsTo
    {
        return $this->belongsTo(Barber::class);
    }
}
