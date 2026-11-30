<?php

use App\Enums\WaitlistStatus;
use App\Exceptions\BookingRuleException;
use App\Models\WaitlistEntry;
use App\Services\BookingNotifier;
use App\Services\WaitlistService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::public'), Title('Cupo disponible')] class extends Component {
    #[Locked]
    public int $entryId;

    public ?string $error = null;

    public function mount(WaitlistEntry $entry): void
    {
        $this->entryId = $entry->id;
    }

    #[Computed]
    public function entry(): WaitlistEntry
    {
        return WaitlistEntry::with(['offer', 'offer.entries'])->findOrFail($this->entryId);
    }

    /** open | taken | gone (tomado por otro) | expired | fulfilled */
    #[Computed]
    public function state(): string
    {
        $e = $this->entry;
        if ($e->status === WaitlistStatus::Fulfilled) {
            return 'fulfilled';
        }
        $offer = $e->offer;
        if (! $offer) {
            return 'expired';
        }
        if ($offer->status === 'tomada') {
            return 'gone';
        }
        if ($offer->status !== 'abierta' || $offer->slot_starts_at->isPast()) {
            return 'expired';
        }

        return 'open';
    }

    public function claim(WaitlistService $waitlist, BookingNotifier $notifier)
    {
        try {
            $appointment = $waitlist->claim($this->entry);
        } catch (BookingRuleException $e) {
            $this->error = $e->getMessage();
            unset($this->entry, $this->state);

            return;
        }

        return $this->redirect($notifier->manageUrl($appointment));
    }
}; ?>

<div class="space-y-6">
    @php $e = $this->entry; @endphp
    <div class="space-y-4 rounded-2xl border {{ $this->state === 'open' ? 'border-lime/40' : 'border-line' }} bg-surface p-5">
        @if ($this->state === 'open')
            <div>
                <p class="text-xs font-semibold uppercase tracking-wide text-lime">Se liberó un cupo</p>
                <h1 class="mt-1 text-2xl font-semibold tracking-tight" data-test="offer-time">{{ $e->offer->slot_starts_at->translatedFormat('l j \d\e F') }}, {{ $e->offer->slot_starts_at->format('g:i a') }}</h1>
                <p class="mt-1 text-sm text-muted">Hola {{ $e->name }}. El primero que confirme se queda con el turno ({{ $e->duration_minutes }} min).</p>
            </div>
            <flux:button variant="primary" class="w-full" wire:click="claim" data-test="claim">Tomar este turno</flux:button>
        @elseif ($this->state === 'gone')
            <h1 class="text-2xl font-semibold tracking-tight" data-test="state">Ya fue tomado</h1>
            <p class="text-sm text-muted">Otra persona confirmó antes. Sigues en la lista de espera: si se libera otro cupo, te avisamos.</p>
        @elseif ($this->state === 'fulfilled')
            <h1 class="text-2xl font-semibold tracking-tight" data-test="state">¡Ya tienes tu turno!</h1>
            @if ($e->appointment_id)
                <a class="text-lime underline" href="{{ app(\App\Services\BookingNotifier::class)->manageUrl(\App\Models\Appointment::find($e->appointment_id)) }}">Ver mi turno</a>
            @endif
        @else
            <h1 class="text-2xl font-semibold tracking-tight" data-test="state">Esta oferta ya no está disponible</h1>
            <p class="text-sm text-muted">El cupo venció o ya no se puede reservar. Puedes buscar otra hora en la página principal.</p>
        @endif

        @if ($error)
            <p class="text-sm text-brick" data-test="claim-error">{{ $error }}</p>
        @endif
    </div>
</div>
