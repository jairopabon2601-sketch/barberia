<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['slot_starts_at', 'status', 'taken_entry_id'])]
class WaitlistOffer extends Model
{
    protected function casts(): array
    {
        return ['slot_starts_at' => 'datetime'];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(WaitlistEntry::class, 'offer_id');
    }

    public function isOpen(): bool
    {
        return $this->status === 'abierta';
    }
}
