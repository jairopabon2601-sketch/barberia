<?php

use App\Enums\WaitlistSlot;
use App\Exceptions\BookingRuleException;
use App\Exceptions\SlotUnavailableException;
use App\Models\Customer;
use App\Models\Service;
use App\Services\AppointmentBooker;
use App\Services\Availability\AvailabilityService;
use App\Services\BookingNotifier;
use App\Services\WaitlistService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts::public'), Title('Reservar turno')] class extends Component {
    public array $serviceIds = [];
    public ?string $date = null;
    public ?string $time = null;
    public string $name = '';
    public string $phone = '';
    public string $slotPref = 'cualquiera';
    public bool $waitlisted = false;

    #[Computed]
    public function services()
    {
        return Service::active()->orderBy('id')->get();
    }

    #[Computed]
    public function chosen()
    {
        return $this->services->whereIn('id', $this->serviceIds);
    }

    #[Computed]
    public function duration(): int
    {
        return (int) $this->chosen->sum('duration_minutes');
    }

    #[Computed]
    public function total(): int
    {
        return (int) $this->chosen->sum('price');
    }

    /** Días abiertos de la ventana de reserva, con indicador de si tienen horas. */
    #[Computed]
    public function days(): array
    {
        if ($this->duration === 0) {
            return [];
        }
        $av = app(AvailabilityService::class);

        return $av->openDays()->map(fn (CarbonImmutable $d) => [
            'date' => $d->toDateString(),
            'label' => $d->translatedFormat('D'),
            'day' => $d->day,
            'month' => $d->translatedFormat('M'),
            'hasSlots' => $av->slotsForDate($d, $this->duration)->isNotEmpty(),
        ])->all();
    }

    /** @return array{morning: list<string>, afternoon: list<string>} */
    #[Computed]
    public function timeSlots(): array
    {
        if (! $this->date || $this->duration === 0) {
            return ['morning' => [], 'afternoon' => []];
        }
        $all = app(AvailabilityService::class)->slotsForDate(CarbonImmutable::parse($this->date), $this->duration);

        return [
            'morning' => $all->filter(fn ($t) => $t->hour < 12)->map->format('H:i')->values()->all(),
            'afternoon' => $all->filter(fn ($t) => $t->hour >= 12)->map->format('H:i')->values()->all(),
        ];
    }

    #[Computed]
    public function dateHasSlots(): bool
    {
        return $this->timeSlots['morning'] !== [] || $this->timeSlots['afternoon'] !== [];
    }

    public function toggleService(int $id): void
    {
        $this->serviceIds = in_array($id, $this->serviceIds)
            ? array_values(array_diff($this->serviceIds, [$id]))
            : [...$this->serviceIds, $id];
        $this->time = null;
        $this->waitlisted = false;
        $this->resetErrorBag();
    }

    public function selectDate(string $date): void
    {
        $this->date = $date;
        $this->time = null;
        $this->waitlisted = false;
        $this->resetErrorBag();
    }

    public function selectTime(string $time): void
    {
        $this->time = $time;
        $this->resetErrorBag();
    }

    protected function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'phone' => ['required', function ($attribute, $value, $fail) {
                if (! preg_match('/^3\d{9}$/', (string) Customer::normalizePhone($value))) {
                    $fail('Escribe un celular colombiano de 10 dígitos, por ejemplo 300 123 4567.');
                }
            }],
        ];
    }

    protected function messages(): array
    {
        return ['name.required' => 'Escribe tu nombre.', 'name.min' => 'Escribe tu nombre.', 'phone.required' => 'Escribe tu celular.'];
    }

    private function throttled(string $bucket): bool
    {
        $key = $bucket.':'.request()->ip();
        if (RateLimiter::tooManyAttempts($key, 8)) {
            $this->addError('time', 'Demasiados intentos. Espera un minuto e inténtalo de nuevo.');

            return true;
        }
        RateLimiter::hit($key, 60);

        return false;
    }

    public function reserve(AppointmentBooker $booker, BookingNotifier $notifier)
    {
        if (! $this->date || ! $this->time || $this->duration === 0) {
            $this->addError('time', 'Elige servicio, día y hora.');

            return;
        }
        $this->validate();
        if ($this->throttled('booking')) {
            return;
        }

        try {
            $appointment = $booker->book(
                ['name' => trim($this->name), 'phone' => $this->phone],
                $this->serviceIds,
                CarbonImmutable::parse($this->date.' '.$this->time),
            );
        } catch (SlotUnavailableException $e) {
            $this->time = null;
            unset($this->timeSlots, $this->dateHasSlots, $this->days);
            $this->addError('time', $e->getMessage());

            return;
        } catch (BookingRuleException $e) {
            $this->addError('phone', $e->getMessage());

            return;
        }

        return $this->redirect($notifier->manageUrl($appointment));
    }

    public function joinWaitlist(WaitlistService $waitlist): void
    {
        $this->validate();
        if ($this->throttled('waitlist')) {
            return;
        }

        try {
            $waitlist->join(
                ['name' => trim($this->name), 'phone' => $this->phone],
                $this->serviceIds,
                CarbonImmutable::parse($this->date),
                WaitlistSlot::from($this->slotPref),
            );
        } catch (BookingRuleException $e) {
            $this->addError('phone', $e->getMessage());

            return;
        }

        $this->waitlisted = true;
    }
}; ?>

<div class="space-y-8">
    <div>
        <h1 class="text-2xl font-semibold tracking-tight">Reserva tu turno</h1>
        <p class="mt-1 text-sm text-zinc-600">Elige tus servicios, el día y la hora. Sin crear cuenta.</p>
    </div>

    {{-- 1. Servicios --}}
    <section class="space-y-3" data-test="step-services">
        <h2 class="text-sm font-semibold uppercase tracking-wide text-copper-dark">1 · Servicios</h2>
        <div class="space-y-2">
            @foreach ($this->services as $service)
                @php $on = in_array($service->id, $serviceIds); @endphp
                <button type="button" wire:key="svc-{{ $service->id }}" wire:click="toggleService({{ $service->id }})"
                    class="flex w-full items-center gap-3 rounded-xl border p-4 text-start transition {{ $on ? 'border-ink bg-ink text-cream' : 'border-cream-dark bg-white/60 hover:border-copper' }}">
                    <span class="flex size-5 shrink-0 items-center justify-center rounded border {{ $on ? 'border-cream bg-cream text-ink' : 'border-zinc-400' }}">
                        @if ($on) <svg class="size-3.5" viewBox="0 0 20 20" fill="currentColor"><path d="M16.7 5.3a1 1 0 0 1 0 1.4l-8 8a1 1 0 0 1-1.4 0l-4-4a1 1 0 1 1 1.4-1.4L8 12.6l7.3-7.3a1 1 0 0 1 1.4 0z"/></svg> @endif
                    </span>
                    <span class="flex-1">
                        <span class="block font-medium">{{ $service->name }}</span>
                        <span class="block text-sm {{ $on ? 'text-cream/70' : 'text-zinc-600' }}">{{ $service->duration_minutes }} min</span>
                    </span>
                    <span class="font-medium {{ $on ? 'text-cream' : 'text-copper-dark' }}">${{ number_format($service->price, 0, ',', '.') }}</span>
                </button>
            @endforeach
        </div>
        @if ($this->duration > 0)
            <p class="text-sm text-zinc-700" data-test="summary">Total: <strong>{{ $this->duration }} min</strong> · <strong class="text-copper-dark">${{ number_format($this->total, 0, ',', '.') }}</strong></p>
        @endif
    </section>

    {{-- 2. Día --}}
    @if ($this->duration > 0)
        <section class="space-y-3" data-test="step-date">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-copper-dark">2 · Día</h2>
            <div class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-2">
                @foreach ($this->days as $d)
                    @php $sel = $date === $d['date']; @endphp
                    <button type="button" wire:key="day-{{ $d['date'] }}" wire:click="selectDate('{{ $d['date'] }}')"
                        class="flex w-16 shrink-0 flex-col items-center rounded-xl border px-2 py-3 text-center transition {{ $sel ? 'border-ink bg-ink text-cream' : ($d['hasSlots'] ? 'border-cream-dark bg-white/60 hover:border-copper' : 'border-dashed border-zinc-300 text-zinc-500') }}">
                        <span class="text-xs uppercase">{{ $d['label'] }}</span>
                        <span class="text-xl font-semibold leading-tight">{{ $d['day'] }}</span>
                        <span class="text-xs">{{ $d['month'] }}</span>
                        @unless ($d['hasSlots']) <span class="mt-1 text-[10px] leading-none">Sin horas</span> @endunless
                    </button>
                @endforeach
            </div>
        </section>
    @endif

    {{-- 3. Hora / lista de espera --}}
    @if ($this->duration > 0 && $date)
        @if ($this->dateHasSlots)
            <section class="space-y-3" data-test="step-time">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-copper-dark">3 · Hora</h2>
                @foreach (['morning' => 'Mañana', 'afternoon' => 'Tarde'] as $key => $label)
                    @if ($this->timeSlots[$key])
                        <div>
                            <p class="mb-2 text-xs font-medium text-zinc-500">{{ $label }}</p>
                            <div class="grid grid-cols-4 gap-2">
                                @foreach ($this->timeSlots[$key] as $t)
                                    <button type="button" wire:key="t-{{ $t }}" wire:click="selectTime('{{ $t }}')"
                                        class="rounded-lg border py-2 text-sm transition {{ $time === $t ? 'border-ink bg-ink text-cream' : 'border-cream-dark bg-white/60 hover:border-copper' }}">
                                        {{ \Carbon\Carbon::createFromFormat('H:i', $t)->format('g:i') }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endif
                @endforeach
                @error('time') <p class="text-sm text-brick" data-test="time-error">{{ $message }}</p> @enderror
            </section>
        @else
            <section class="space-y-4 rounded-xl border border-cream-dark bg-white/60 p-4" data-test="step-waitlist">
                @if ($waitlisted)
                    <p class="font-medium" data-test="waitlist-done">Listo, quedaste en la lista de espera.</p>
                    <p class="text-sm text-zinc-600">Si se libera un cupo ese día te avisaremos por mensaje.</p>
                @else
                    <div>
                        <h2 class="font-semibold">Ese día no tiene horas disponibles</h2>
                        <p class="text-sm text-zinc-600">Elige otro día o déjanos tus datos: si se libera un cupo, te avisamos.</p>
                    </div>
                    <form wire:submit="joinWaitlist" class="space-y-3">
                        <flux:input wire:model="name" label="Nombre" required />
                        <flux:input wire:model="phone" label="Celular" type="tel" inputmode="numeric" placeholder="300 123 4567" required />
                        <flux:radio.group wire:model="slotPref" label="¿Qué franja te sirve?" variant="segmented">
                            @foreach (\App\Enums\WaitlistSlot::cases() as $slot)
                                <flux:radio value="{{ $slot->value }}" label="{{ $slot->label() }}" />
                            @endforeach
                        </flux:radio.group>
                        @error('time') <p class="text-sm text-brick">{{ $message }}</p> @enderror
                        <flux:button type="submit" variant="primary" class="w-full">Avisarme si se libera un cupo</flux:button>
                    </form>
                @endif
            </section>
        @endif
    @endif

    {{-- 4. Datos --}}
    @if ($time)
        <section class="space-y-4" data-test="step-details">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-copper-dark">4 · Tus datos</h2>
            <form wire:submit="reserve" class="space-y-4">
                <flux:input wire:model="name" label="Nombre" autocomplete="name" required />
                <flux:input wire:model="phone" label="Celular" type="tel" inputmode="numeric" autocomplete="tel" placeholder="300 123 4567" required />
                <flux:button type="submit" variant="primary" class="w-full" data-test="reserve">
                    Confirmar turno · {{ \Carbon\Carbon::parse($date)->translatedFormat('D j M') }}, {{ \Carbon\Carbon::createFromFormat('H:i', $time)->format('g:i a') }}
                </flux:button>
            </form>
        </section>
    @endif
</div>
