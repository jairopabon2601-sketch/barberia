<?php

use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Services\AppointmentManager;
use Flux\Flux;
use Illuminate\Auth\Access\AuthorizationException;
use App\Services\BarberAccess;
use App\Services\CalendarService;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Calendario')] class extends Component {
    public string $month = '';      // Y-m
    public string $selected = '';   // Y-m-d
    public string $barberId = '';   // '' = todos (solo administrador)
    public bool $showCanceled = false;

    // Liberar cupo
    public ?int $releaseId = null;
    public string $releaseReason = '';
    public bool $releaseNotify = false;

    // Mover reserva
    public ?int $moveId = null;
    public string $moveDate = '';
    public ?string $moveTime = null;
    public bool $moveNotify = true;

    public function mount(): void
    {
        $this->month = now()->format('Y-m');
        $this->selected = now()->toDateString();
        $user = auth()->user();
        $this->barberId = $user->isAdmin() ? '' : (string) ($user->barber?->id ?? '');
    }

    /** null = todos los barberos; un barbero solo puede ver el suyo aunque manipule el id. */
    #[Computed]
    public function scope(): ?Barber
    {
        $user = auth()->user();
        if (! $user->isAdmin() && ! $user->barber) {
            return null; // sin perfil de barbero: la vista muestra un aviso
        }

        try {
            return app(CalendarService::class)->scopeFor($user, $this->barberId !== '' ? (int) $this->barberId : null, app(BarberAccess::class));
        } catch (AuthorizationException) {
            abort(403, 'No tienes acceso a esa agenda.');
        }
    }

    #[Computed]
    public function barbers()
    {
        return Barber::active()->orderBy('name')->get();
    }

    #[Computed]
    public function monthStart(): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m', $this->month);
    }

    #[Computed]
    public function summary(): array
    {
        return app(CalendarService::class)->month($this->scope, $this->monthStart);
    }

    #[Computed]
    public function dayList()
    {
        return app(CalendarService::class)->day($this->scope, CarbonImmutable::parse($this->selected), $this->showCanceled);
    }

    public function shift(int $months): void
    {
        $this->month = $this->monthStart->addMonthsNoOverflow($months)->format('Y-m');
        $this->selected = $this->monthStart->isSameMonth(now()) ? now()->toDateString() : $this->monthStart->toDateString();
        unset($this->monthStart, $this->summary, $this->dayList);
    }

    public function today(): void
    {
        $this->month = now()->format('Y-m');
        $this->selected = now()->toDateString();
        unset($this->monthStart, $this->summary, $this->dayList);
    }

    public function updatedShowCanceled(): void
    {
        unset($this->dayList);
    }

    public function updatedBarberId(): void
    {
        unset($this->scope, $this->summary, $this->dayList);
    }

    // ---- acciones sobre una reserva ----

    /** La reserva debe ser de una agenda a la que el usuario tiene acceso. */
    private function appointment(int $id): Appointment
    {
        $appointment = Appointment::with(['customer', 'barber', 'services'])->findOrFail($id);
        abort_unless(app(BarberAccess::class)->canAccess(auth()->user(), $appointment->barber), 403, 'Esa reserva no es de tu agenda.');

        return $appointment;
    }

    private function refreshData(): void
    {
        unset($this->summary, $this->dayList, $this->moveOptions);
    }

    public function openRelease(int $id): void
    {
        $a = $this->appointment($id);
        $this->releaseId = $a->id;
        $this->releaseReason = '';
        $this->releaseNotify = (bool) $a->customer->phone;
        Flux::modal('release')->show();
    }

    public function release(): void
    {
        try {
            app(AppointmentManager::class)->cancelByBarber($this->appointment((int) $this->releaseId), $this->releaseReason, $this->releaseNotify);
            Flux::modal('release')->close();
            Flux::toast(variant: 'success', text: 'Cupo liberado.');
        } catch (BookingRuleException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());
        }
        $this->refreshData();
    }

    public function openMove(int $id): void
    {
        $a = $this->appointment($id);
        $this->moveId = $a->id;
        $this->moveDate = $a->starts_at->toDateString();
        $this->moveTime = null;
        $this->moveNotify = (bool) $a->customer->phone;
        $this->resetErrorBag();
        unset($this->moveOptions);
        Flux::modal('move')->show();
    }

    public function updatedMoveDate(): void
    {
        $this->moveTime = null;
        unset($this->moveOptions);
    }

    /** Horas libres (con el mismo barbero) del día elegido. */
    #[Computed]
    public function moveOptions(): array
    {
        if (! $this->moveId || ! $this->moveDate) {
            return [];
        }

        return app(AppointmentManager::class)->moveOptions($this->appointment($this->moveId), CarbonImmutable::parse($this->moveDate))
            ->map->format('H:i')->values()->all();
    }

    public function move(): void
    {
        if (! $this->moveId || ! $this->moveDate || ! $this->moveTime) {
            $this->addError('moveTime', 'Elige el día y la hora.');

            return;
        }
        try {
            app(AppointmentManager::class)->moveByBarber($this->appointment($this->moveId), CarbonImmutable::parse($this->moveDate.' '.$this->moveTime), $this->moveNotify);
            Flux::modal('move')->close();
            Flux::toast(variant: 'success', text: 'Reserva movida.');
            $this->selected = $this->moveDate;
            $this->month = CarbonImmutable::parse($this->moveDate)->format('Y-m');
            unset($this->monthStart);
        } catch (BookingRuleException $e) {
            $this->moveTime = null;
            $this->addError('moveTime', $e->getMessage());
        }
        $this->refreshData();
    }

    public function select(string $date): void
    {
        $this->selected = CarbonImmutable::parse($date)->toDateString();
        unset($this->dayList);
    }
}; ?>

<div class="mx-auto w-full max-w-3xl space-y-6" wire:poll.60s.visible>
    @if (! $this->scope && ! auth()->user()->isAdmin())
        <div class="rounded-2xl border border-line bg-surface p-6">
            <flux:heading size="lg">Sin perfil de barbero</flux:heading>
            <flux:text class="mt-2">Tu usuario no tiene un perfil de barbero activo. Pídele al administrador que lo cree en Configuración → Barberos.</flux:text>
        </div>
    @else
        @php
            $start = $this->monthStart;
            $offset = $start->dayOfWeekIso - 1; // la semana empieza en lunes
            $selectedDate = \Carbon\CarbonImmutable::parse($selected);
        @endphp

        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">Calendario</h1>
                <p class="text-sm text-muted">Reservas de los próximos días y de los pasados.</p>
            </div>
            @if (auth()->user()->isAdmin())
                <flux:select wire:model.live="barberId" class="max-w-56" aria-label="Barbero">
                    <flux:select.option value="">Todos los barberos</flux:select.option>
                    @foreach ($this->barbers as $b) <flux:select.option value="{{ $b->id }}">{{ $b->name }}</flux:select.option> @endforeach
                </flux:select>
            @endif
        </div>

        {{-- Mes --}}
        <section class="rounded-2xl border border-line bg-surface p-4 space-y-3" data-test="month">
            <div class="flex items-center justify-between">
                <flux:button size="sm" variant="ghost" icon="chevron-left" wire:click="shift(-1)" aria-label="Mes anterior" data-test="prev" />
                <div class="text-center">
                    <p class="font-semibold capitalize" data-test="month-title">{{ $start->translatedFormat('F Y') }}</p>
                    @unless ($start->isSameMonth(now())) <button type="button" class="text-xs text-lime" wire:click="today">Ir a hoy</button> @endunless
                </div>
                <flux:button size="sm" variant="ghost" icon="chevron-right" wire:click="shift(1)" aria-label="Mes siguiente" data-test="next" />
            </div>

            <div class="grid grid-cols-7 gap-1 text-center text-xs text-muted">
                @foreach (['L', 'M', 'M', 'J', 'V', 'S', 'D'] as $d) <span>{{ $d }}</span> @endforeach
            </div>

            <div class="grid grid-cols-7 gap-1">
                @for ($i = 0; $i < $offset; $i++) <span></span> @endfor
                @foreach ($this->summary as $date => $info)
                    @php
                        $isSel = $date === $selected;
                        $isToday = $date === now()->toDateString();
                    @endphp
                    <button type="button" wire:key="d-{{ $date }}" wire:click="select('{{ $date }}')" data-date="{{ $date }}"
                        class="relative flex aspect-square flex-col items-center justify-center rounded-xl border text-sm transition
                            {{ $isSel ? 'border-lime bg-lime/15' : 'border-transparent hover:border-line' }}
                            {{ $info['open'] ? '' : 'opacity-40' }}">
                        <span class="{{ $isToday ? 'flex size-6 items-center justify-center rounded-full bg-lime font-semibold text-lime-ink' : '' }}">{{ \Carbon\CarbonImmutable::parse($date)->day }}</span>
                        @if ($info['total'] > 0)
                            <span class="mt-0.5 rounded-full bg-surface-2 px-1.5 text-[10px] font-semibold leading-4 {{ $info['pending'] > 0 ? 'text-lime' : 'text-muted' }}" data-test="count-{{ $date }}">{{ $info['total'] }}</span>
                        @endif
                    </button>
                @endforeach
            </div>
            <p class="text-xs text-muted">El número es la cantidad de reservas del día. Los días apagados no atiende ningún barbero.</p>
        </section>

        {{-- Día --}}
        <section class="space-y-3" data-test="day">
            <div class="flex items-center justify-between gap-3">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-muted" data-test="day-title">{{ $selectedDate->translatedFormat('l j \d\e F') }}</h2>
                @if (($this->summary[$selected]['canceled'] ?? 0) > 0)
                    <flux:switch wire:model.live="showCanceled" :label="'Canceladas ('.$this->summary[$selected]['canceled'].')'" />
                @endif
            </div>

            @forelse ($this->dayList as $a)
                @php
                    $statusLabel = ['agendado' => ['Agendado', 'text-muted'], 'en_atencion' => ['En atención', 'text-lime'], 'completado' => ['Completado', 'text-lime'], 'no_llego' => ['No llegó', 'text-brick'], 'pospuesto' => ['Pospuesto', 'text-brick'], 'cancelado' => ['Cancelado', 'text-brick']][$a->status->value] ?? [$a->status->label(), 'text-muted'];
                    $canceled = $a->status === \App\Enums\AppointmentStatus::Canceled;
                @endphp
                <div wire:key="a-{{ $a->id }}" class="flex items-start gap-3 rounded-2xl border border-line bg-surface p-4 {{ $canceled ? 'opacity-60' : '' }}">
                    <div class="w-16 shrink-0 text-center">
                        <p class="font-semibold">{{ $a->starts_at->format('g:i') }}</p>
                        <p class="text-xs text-muted">{{ $a->starts_at->format('a') }}</p>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="font-medium {{ $canceled ? 'line-through' : '' }}">{{ $a->customer->name }}</p>
                        <p class="text-sm text-muted">{{ $a->services->pluck('name')->join(' + ') }} · {{ $a->durationMinutes() }} min</p>
                        <p class="text-sm"><span class="{{ $statusLabel[1] }}">{{ $statusLabel[0] }}</span>
                            @if (! $this->scope) <span class="text-muted">· {{ $a->barber->name }}</span> @endif
                            @if ($a->origin === \App\Enums\AppointmentOrigin::Web) <span class="text-muted">· web</span> @endif
                        </p>
                    </div>
                    @if ($a->customer->phone && ! $canceled)
                        <a href="tel:{{ $a->customer->phone }}" class="shrink-0 rounded-lg border border-line px-3 py-1.5 text-xs text-fg hover:border-lime" aria-label="Llamar a {{ $a->customer->name }}">Llamar</a>
                    @endif
                </div>
                @if (in_array($a->status, [\App\Enums\AppointmentStatus::Scheduled, \App\Enums\AppointmentStatus::Postponed], true) && $a->starts_at->isFuture())
                    <div class="-mt-1 mb-1 grid grid-cols-2 gap-2 ps-2">
                        <flux:button size="sm" wire:click="openMove({{ $a->id }})" data-test="move-{{ $a->id }}">Mover</flux:button>
                        <flux:button size="sm" wire:click="openRelease({{ $a->id }})" data-test="release-{{ $a->id }}">Liberar cupo</flux:button>
                    </div>
                @endif
            @empty
                <p class="rounded-2xl border border-dashed border-line p-4 text-sm text-muted" data-test="day-empty">No hay reservas este día.</p>
            @endforelse
        </section>
    @endif

    <flux:modal name="release" class="w-full max-w-sm">
        <form wire:submit="release" class="space-y-5">
            <flux:heading size="lg">Liberar cupo</flux:heading>
            <flux:text>Se cancela esta reserva y su hora queda libre.</flux:text>
            <flux:input wire:model="releaseReason" label="Motivo (opcional)" />
            <flux:switch wire:model="releaseNotify" label="Avisar al cliente" />
            <flux:button type="submit" variant="primary" class="w-full" data-test="release-confirm">Cancelar reserva</flux:button>
        </form>
    </flux:modal>

    <flux:modal name="move" class="w-full max-w-md">
        <form wire:submit="move" class="space-y-5">
            <flux:heading size="lg">Mover reserva</flux:heading>
            <flux:text>Se mueve con el mismo barbero, respetando el horario y el hueco libre entre citas.</flux:text>
            <flux:input type="date" wire:model.live="moveDate" label="Día" min="{{ now()->toDateString() }}" data-test="move-date" />
            @if ($moveDate)
                @php $options = $this->moveOptions; @endphp
                @if ($options)
                    <div class="grid max-h-52 grid-cols-4 gap-2 overflow-y-auto pe-1" data-test="move-slots">
                        @foreach ($options as $t)
                            <button type="button" wire:key="mt-{{ $t }}" wire:click="$set('moveTime', '{{ $t }}')"
                                class="rounded-lg border py-2 text-sm {{ $moveTime === $t ? 'border-lime bg-lime text-lime-ink' : 'border-line bg-surface hover:border-lime' }}">
                                {{ \Carbon\Carbon::createFromFormat('H:i', $t)->format('g:i') }}
                            </button>
                        @endforeach
                    </div>
                @else
                    <p class="text-sm text-muted" data-test="move-none">No hay horas libres ese día para este barbero.</p>
                @endif
            @endif
            @error('moveTime') <p class="text-sm text-brick" data-test="move-error">{{ $message }}</p> @enderror
            <flux:switch wire:model="moveNotify" label="Avisar al cliente" />
            <flux:button type="submit" variant="primary" class="w-full" :disabled="! $moveTime" data-test="move-confirm">Mover reserva</flux:button>
        </form>
    </flux:modal>
</div>
