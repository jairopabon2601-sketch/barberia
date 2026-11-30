<?php

use App\Models\Barber;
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
            @empty
                <p class="rounded-2xl border border-dashed border-line p-4 text-sm text-muted" data-test="day-empty">No hay reservas este día.</p>
            @endforelse
        </section>
    @endif
</div>
