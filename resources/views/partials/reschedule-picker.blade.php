{{-- Selector de nuevo día y hora. Variables: $confirm (acción), $label, $days, $timeSlots, $date, $time --}}
<section class="space-y-4 rounded-xl border border-line bg-surface p-4" data-test="reschedule">
    <h2 class="font-semibold">Elige el nuevo día y hora</h2>
    <div class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-2">
        @foreach ($days as $d)
            <button type="button" wire:key="rd-{{ $d['date'] }}" wire:click="selectDate('{{ $d['date'] }}')"
                class="flex w-16 shrink-0 flex-col items-center rounded-xl border px-2 py-3 {{ $date === $d['date'] ? 'border-lime bg-lime text-lime-ink' : 'border-line bg-surface hover:border-lime' }}">
                <span class="text-xs uppercase">{{ $d['label'] }}</span>
                <span class="text-xl font-semibold leading-tight">{{ $d['day'] }}</span>
                <span class="text-xs">{{ $d['month'] }}</span>
            </button>
        @endforeach
    </div>
    @if ($date)
        <div class="grid grid-cols-4 gap-2">
            @foreach ($timeSlots as $t)
                <button type="button" wire:key="rt-{{ $t }}" wire:click="selectTime('{{ $t }}')"
                    class="rounded-lg border py-2 text-sm {{ $time === $t ? 'border-lime bg-lime text-lime-ink' : 'border-line bg-surface hover:border-lime' }}">
                    {{ \Carbon\Carbon::createFromFormat('H:i', $t)->format('g:i') }}
                </button>
            @endforeach
        </div>
    @endif
    @error('time') <p class="text-sm text-brick" data-test="time-error">{{ $message }}</p> @enderror
    <div class="flex gap-2">
        <flux:button wire:click="{{ $confirm }}" variant="primary" class="flex-1" :disabled="! $time" data-test="confirm-change">{{ $label }}</flux:button>
        <flux:button wire:click="cancelReschedule">Volver</flux:button>
    </div>
</section>
