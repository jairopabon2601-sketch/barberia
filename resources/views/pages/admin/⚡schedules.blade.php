<?php

use App\Models\Barber;
use App\Services\ScheduleService;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Horarios')] class extends Component {
    public string $target = 'general'; // 'general' o id de barbero
    public array $week = [];

    public function mount(ScheduleService $schedules): void
    {
        $this->loadWeek($schedules);
    }

    #[Computed]
    public function barbers()
    {
        return Barber::orderBy('name')->get();
    }

    #[Computed]
    public function barber(): ?Barber
    {
        return $this->target === 'general' ? null : Barber::find($this->target);
    }

    #[Computed]
    public function inherits(): bool
    {
        return $this->barber && ! $this->barber->hasOwnSchedule();
    }

    public function updatedTarget(): void
    {
        $this->resetValidation();
        $this->loadWeek(app(ScheduleService::class));
    }

    private function loadWeek(ScheduleService $schedules): void
    {
        // Un barbero que hereda ve (solo lectura) el horario general.
        $this->week = $schedules->week($this->barber && $this->barber->hasOwnSchedule() ? $this->barber : null);
    }

    public function addRange(int $day): void
    {
        $this->week[$day][] = ['start' => '09:00', 'end' => '13:00'];
    }

    public function removeRange(int $day, int $index): void
    {
        unset($this->week[$day][$index]);
        $this->week[$day] = array_values($this->week[$day]);
    }

    public function save(ScheduleService $schedules): void
    {
        $schedules->saveWeek($this->barber, $this->week);
        unset($this->barber, $this->inherits);
        $this->loadWeek($schedules);
        Flux::toast(variant: 'success', text: 'Horario guardado.');
    }

    public function customize(ScheduleService $schedules): void
    {
        $schedules->customize($this->barber);
        unset($this->barber, $this->inherits);
        $this->loadWeek($schedules);
    }

    public function inheritGeneral(ScheduleService $schedules): void
    {
        $schedules->inheritGeneral($this->barber);
        unset($this->barber, $this->inherits);
        $this->loadWeek($schedules);
        Flux::toast(variant: 'success', text: 'Ahora usa el horario general.');
    }
}; ?>

<section class="w-full max-w-3xl mx-auto space-y-6">
    <div>
        <flux:heading size="xl" level="1">Horarios</flux:heading>
        <flux:subheading>Varios rangos por día permiten la pausa de almuerzo. Un día sin rangos queda cerrado.</flux:subheading>
    </div>

    <flux:select wire:model.live="target" label="Horario de">
        <flux:select.option value="general">Horario general</flux:select.option>
        @foreach ($this->barbers as $b)
            <flux:select.option value="{{ $b->id }}">{{ $b->name }}</flux:select.option>
        @endforeach
    </flux:select>

    @if ($this->inherits)
        <div class="flex flex-wrap items-center gap-3 rounded-xl border border-copper/40 bg-copper/10 p-4 text-sm">
            <span class="flex-1">{{ $this->barber->name }} usa el horario general (abajo, solo lectura).</span>
            <flux:button size="sm" wire:click="customize">Personalizar horario</flux:button>
        </div>
    @endif

    <form wire:submit="save" class="space-y-3">
        @foreach (\App\Services\ScheduleService::WEEKDAYS as $day => $label)
            <div wire:key="day-{{ $target }}-{{ $day }}" class="rounded-xl border border-cream-dark bg-white/60 p-4 space-y-2">
                <div class="flex items-center justify-between">
                    <span class="font-medium">{{ $label }}</span>
                    @if (empty($week[$day])) <flux:badge size="sm" color="zinc">Cerrado</flux:badge> @endif
                    @unless ($this->inherits)
                        <flux:button size="xs" icon="plus" type="button" wire:click="addRange({{ $day }})">Rango</flux:button>
                    @endunless
                </div>
                @foreach ($week[$day] ?? [] as $i => $range)
                    <div wire:key="range-{{ $target }}-{{ $day }}-{{ $i }}" class="flex items-center gap-2">
                        <flux:input type="time" wire:model="week.{{ $day }}.{{ $i }}.start" :disabled="$this->inherits" />
                        <span>–</span>
                        <flux:input type="time" wire:model="week.{{ $day }}.{{ $i }}.end" :disabled="$this->inherits" />
                        @unless ($this->inherits)
                            <flux:button size="sm" variant="ghost" icon="trash" type="button" wire:click="removeRange({{ $day }}, {{ $i }})" aria-label="Quitar" />
                        @endunless
                    </div>
                    @error("week.$day.$i.start") <flux:text class="text-brick text-sm">{{ $message }}</flux:text> @enderror
                    @error("week.$day.$i.end") <flux:text class="text-brick text-sm">{{ $message }}</flux:text> @enderror
                @endforeach
                @error("week.$day") <flux:text class="text-brick text-sm">{{ $message }}</flux:text> @enderror
            </div>
        @endforeach

        @unless ($this->inherits)
            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="primary" class="flex-1">Guardar horario</flux:button>
                @if ($this->barber)
                    <flux:button type="button" wire:click="inheritGeneral" wire:confirm="¿Volver al horario general? Se borra el horario propio.">Usar horario general</flux:button>
                @endif
            </div>
        @endunless
    </form>
</section>
