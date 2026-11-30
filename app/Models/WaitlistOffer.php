<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property Carbon $slot_starts_at
 * @property string $status
 * @property int|null $taken_entry_id
 * @property-read Collection<int, WaitlistEntry> $entries
 */
#[Fillable(['slot_starts_at', 'status', 'taken_entry_id'])]
class WaitlistOffer extends Model
{
    protected function casts(): array
    {
        return ['slot_starts_at' => 'datetime'];
    }

    /** @return HasMany<WaitlistEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(WaitlistEntry::class, 'offer_id');
    }

    public function isOpen(): bool
    {
        return $this->status === 'abierta';
    }
}
