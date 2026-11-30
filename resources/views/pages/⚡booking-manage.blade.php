<?php

use App\Exceptions\BookingRuleException;
use App\Exceptions\SlotUnavailableException;
use App\Models\Appointment;
use App\Services\AppointmentManager;
use App\Services\Availability\AvailabilityService;
use App\Services\BookingNotifier;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::public'), Title('Tu turno')] class extends Component {
    #[Locked]
    public int $appointmentId;

    public bool $rescheduling = false;
    public ?string $date = null;
    public ?string $time = null;
    public ?string $notice = null;

    public function mount(Appointment $appointment): void
    {
        $this->appointmentId = $appointment->id;
    }

    #[Computed]
    public function appointment(): Appointment
    {
        return Appointment::with(['services', 'barber', 'customer'])->findOrFail($this->appointmentId);
    }

    #[Computed]
    public function canChange(): bool
    {
        return app(AppointmentManager::class)->customerCanChange($this->appointment);
    }

    #[Computed]
    public function days()
    {
        $av = app(AvailabilityService::class);
        $a = $this->appointment;

        return $av->openDays()->map(fn (CarbonImmutable $d) => [
            'date' => $d->toDateString(),
            'label' => $d->translatedFormat('D'),
            'day' => $d->day,
            'month' => $d->translatedFormat('M'),
            'hasSlots' => $av->slotsForDate($d, $a->durationMinutes(), null, $a->id)->isNotEmpty(),
        ])->filter(fn ($d) => $d['hasSlots'])->values()->all();
    }

    #[Computed]
    public function timeSlots(): array
    {
        if (! $this->date) {
            return [];
        }
        $a = $this->appointment;

        return app(AvailabilityService::class)
            ->slotsForDate(CarbonImmutable::parse($this->date), $a->durationMinutes(), null, $a->id)
            ->map->format('H:i')->values()->all();
    }

    public function startReschedule(): void
    {
        $this->rescheduling = true;
        $this->date = $this->time = $this->notice = null;
    }

    public function cancelReschedule(): void
    {
        $this->rescheduling = false;
        $this->date = $this->time = null;
        $this->resetErrorBag();
    }

    public function selectDate(string $date): void
    {
        $this->date = $date;
        $this->time = null;
        $this->resetErrorBag();
    }

    public function selectTime(string $time): void
    {
        $this->time = $time;
    }

    public function confirmReschedule(AppointmentManager $manager): void
    {
        if (! $this->date || ! $this->time) {
            return;
        }
        try {
            $manager->reschedule($this->appointment, CarbonImmutable::parse($this->date.' '.$this->time));
        } catch (SlotUnavailableException $e) {
            $this->time = null;
            unset($this->timeSlots, $this->days);
            $this->addError('time', $e->getMessage());

            return;
        } catch (BookingRuleException $e) {
            $this->addError('time', $e->getMessage());

            return;
        }

        $this->rescheduling = false;
        $this->date = $this->time = null;
        unset($this->appointment, $this->canChange);
        $this->notice = 'Cambiamos tu turno. Te enviamos la confirmación.';
    }

    public function cancelAppointment(AppointmentManager $manager, BookingNotifier $notifier): void
    {
        try {
            $canceled = $manager->cancelByCustomer($this->appointment);
        } catch (BookingRuleException $e) {
            $this->addError('cancel', $e->getMessage());

            return;
        }
        $notifier->canceled($canceled);
        unset($this->appointment, $this->canChange);
        $this->notice = null;
    }
}; ?>

<div class="space-y-6">
    @php $a = $this->appointment; $canceled = $a->status === \App\Enums\AppointmentStatus::Canceled; @endphp

    <div class="rounded-2xl border {{ $canceled ? 'border-zinc-300' : 'border-copper/40' }} bg-white/70 p-5 space-y-4">
        @if ($canceled)
            <div>
                <h1 class="text-2xl font-semibold tracking-tight" data-test="status">Turno cancelado</h1>
                <p class="mt-1 text-sm text-zinc-600">Este turno ya no está activo.</p>
            </div>
        @else
            <div>
                <div class="mb-2 inline-flex size-10 items-center justify-center rounded-full bg-copper text-cream">
                    <svg class="size-5" viewBox="0 0 20 20" fill="currentColor"><path d="M16.7 5.3a1 1 0 0 1 0 1.4l-8 8a1 1 0 0 1-1.4 0l-4-4a1 1 0 1 1 1.4-1.4L8 12.6l7.3-7.3a1 1 0 0 1 1.4 0z"/></svg>
                </div>
                <h1 class="text-2xl font-semibold tracking-tight" data-test="status">¡Turno confirmado!</h1>
                <p class="text-sm text-zinc-600">Hola {{ $a->customer->name }}, te esperamos.</p>
            </div>
        @endif

        <dl class="grid gap-3 border-t border-cream-dark pt-4 text-sm">
            <div class="flex justify-between gap-4"><dt class="text-zinc-500">Día</dt><dd class="font-medium text-end" data-test="when">{{ $a->starts_at->translatedFormat('l j \d\e F') }}</dd></div>
            <div class="flex justify-between gap-4"><dt class="text-zinc-500">Hora</dt><dd class="font-medium">{{ $a->starts_at->format('g:i a') }}</dd></div>
            <div class="flex justify-between gap-4"><dt class="text-zinc-500">Barbero</dt><dd class="font-medium">{{ $a->barber->name }}</dd></div>
            <div class="flex justify-between gap-4"><dt class="text-zinc-500">Servicios</dt><dd class="font-medium text-end">{{ $a->services->pluck('name')->join(', ') }}</dd></div>
            <div class="flex justify-between gap-4"><dt class="text-zinc-500">Total</dt><dd class="font-semibold text-copper-dark">${{ number_format($a->services->sum('price'), 0, ',', '.') }}</dd></div>
        </dl>
    </div>

    @if ($notice)
        <p class="rounded-xl bg-copper/10 p-3 text-sm" data-test="notice">{{ $notice }}</p>
    @endif

    @unless ($canceled)
        @if ($this->canChange)
            @if (! $rescheduling)
                <div class="space-y-3">
                    <flux:button wire:click="startReschedule" class="w-full" data-test="change">Cambiar hora</flux:button>
                    <flux:button wire:click="cancelAppointment" wire:confirm="¿Seguro que quieres cancelar tu turno?" variant="ghost" class="w-full text-brick" data-test="cancel">Cancelar turno</flux:button>
                    @error('cancel') <p class="text-sm text-brick">{{ $message }}</p> @enderror
                </div>
            @else
                <section class="space-y-4 rounded-xl border border-cream-dark bg-white/60 p-4" data-test="reschedule">
                    <h2 class="font-semibold">Elige el nuevo día y hora</h2>
                    <div class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-2">
                        @foreach ($this->days as $d)
                            <button type="button" wire:key="rd-{{ $d['date'] }}" wire:click="selectDate('{{ $d['date'] }}')"
                                class="flex w-16 shrink-0 flex-col items-center rounded-xl border px-2 py-3 {{ $date === $d['date'] ? 'border-ink bg-ink text-cream' : 'border-cream-dark bg-white/60 hover:border-copper' }}">
                                <span class="text-xs uppercase">{{ $d['label'] }}</span>
                                <span class="text-xl font-semibold leading-tight">{{ $d['day'] }}</span>
                                <span class="text-xs">{{ $d['month'] }}</span>
                            </button>
                        @endforeach
                    </div>
                    @if ($date)
                        <div class="grid grid-cols-4 gap-2">
                            @foreach ($this->timeSlots as $t)
                                <button type="button" wire:key="rt-{{ $t }}" wire:click="selectTime('{{ $t }}')"
                                    class="rounded-lg border py-2 text-sm {{ $time === $t ? 'border-ink bg-ink text-cream' : 'border-cream-dark bg-white/60 hover:border-copper' }}">
                                    {{ \Carbon\Carbon::createFromFormat('H:i', $t)->format('g:i') }}
                                </button>
                            @endforeach
                        </div>
                    @endif
                    @error('time') <p class="text-sm text-brick" data-test="time-error">{{ $message }}</p> @enderror
                    <div class="flex gap-2">
                        <flux:button wire:click="confirmReschedule" variant="primary" class="flex-1" :disabled="! $time" data-test="confirm-change">Confirmar cambio</flux:button>
                        <flux:button wire:click="cancelReschedule">Volver</flux:button>
                    </div>
                </section>
            @endif
        @elseif ($a->status === \App\Enums\AppointmentStatus::Scheduled)
            <p class="rounded-xl border border-cream-dark bg-white/60 p-4 text-sm text-zinc-700" data-test="locked">
                Ya no puedes cambiar ni cancelar por la web (falta muy poco para tu turno). Si necesitas hacer un cambio, comunícate con la barbería.
            </p>
        @endif
    @endunless
</div>
