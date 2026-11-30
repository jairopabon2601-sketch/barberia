<?php

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Exceptions\BookingRuleException;
use App\Models\Appointment;
use App\Models\Barber;
use App\Models\GapOpening;
use App\Models\Service;
use App\Services\AppointmentManager;
use App\Enums\ContingencyType;
use App\Services\AttendanceService;
use App\Services\ContingencyService;
use App\Services\GapService;
use App\Services\QueueService;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Panel')] class extends Component {
    public ?int $barberId = null;

    // Anotar en la fila
    public string $joinName = '';
    public string $joinPhone = '';
    public array $joinServices = [];
    public string $joinBarber = 'first';

    // Finalizar
    public ?int $finishId = null;
    public $finishAmount = 0;

    // Liberar cupo
    public ?int $cancelId = null;
    public string $cancelReason = '';
    public bool $cancelNotify = false;

    // Contingencia
    public string $contingencyReason = '';
    public $postponeMinutes = 30;
    public string $cancelDayWhen = 'today';

    public function mount(): void
    {
        $user = auth()->user();
        $this->barberId = $user->barber?->id
            ?? ($user->isAdmin() ? Barber::active()->orderBy('id')->value('id') : null);
    }

    // ---- datos ----

    #[Computed]
    public function barber(): ?Barber
    {
        $barber = $this->barberId ? Barber::find($this->barberId) : null;
        $user = auth()->user();

        // Un barbero solo ve su propio panel; el administrador puede ver el de cualquiera.
        return ($barber && ($user->isAdmin() || $barber->user_id === $user->id)) ? $barber : null;
    }

    #[Computed]
    public function barbers()
    {
        return Barber::active()->orderBy('name')->get();
    }

    #[Computed]
    public function services()
    {
        return Service::active()->orderBy('id')->get();
    }

    #[Computed]
    public function next(): array
    {
        return app(AttendanceService::class)->next($this->barber);
    }

    #[Computed]
    public function queue()
    {
        return app(QueueService::class)->entries($this->barber);
    }

    #[Computed]
    public function agenda()
    {
        return Appointment::with(['customer', 'services'])
            ->where('barber_id', $this->barber->id)
            ->whereDate('starts_at', now()->toDateString())
            ->whereNotIn('status', [AppointmentStatus::Canceled->value, AppointmentStatus::Queued->value])
            ->orderBy('starts_at')->get();
    }

    #[Computed]
    public function gaps(): array
    {
        return app(GapService::class)->freeIntervals($this->barber);
    }

    #[Computed]
    public function contingency()
    {
        return app(ContingencyService::class)->active($this->barber);
    }

    #[Computed]
    public function cancelDayDate(): CarbonImmutable
    {
        return $this->cancelDayWhen === 'tomorrow' ? CarbonImmutable::tomorrow() : CarbonImmutable::today();
    }

    #[Computed]
    public function cancelDayCount(): int
    {
        return app(ContingencyService::class)->previewCancelDay($this->barber, $this->cancelDayDate);
    }

    #[Computed]
    public function stats(): array
    {
        $done = Appointment::where('barber_id', $this->barber->id)
            ->where('status', AppointmentStatus::Completed->value)
            ->whereDate('finished_at', now()->toDateString());

        return ['count' => (clone $done)->count(), 'amount' => (int) (clone $done)->sum('amount_charged')];
    }

    // ---- acciones ----

    private function mine(int $id): Appointment
    {
        return Appointment::where('barber_id', $this->barber->id)->findOrFail($id);
    }

    private function refreshData(): void
    {
        unset($this->next, $this->queue, $this->agenda, $this->gaps, $this->stats, $this->contingency, $this->cancelDayCount);
    }

    private function guard(callable $fn): void
    {
        abort_unless($this->barber, 403);
        try {
            $fn();
        } catch (BookingRuleException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());
        }
        $this->refreshData();
    }

    public function attend(int $id): void
    {
        $this->guard(fn () => app(AttendanceService::class)->start($this->mine($id)));
    }

    public function noShow(int $id): void
    {
        $this->guard(function () use ($id) {
            app(AttendanceService::class)->markNoShow($this->mine($id));
            Flux::toast(text: 'Marcado como "no llegó".');
        });
    }

    public function openFinish(int $id): void
    {
        $a = $this->mine($id);
        $this->finishId = $a->id;
        $this->finishAmount = app(AttendanceService::class)->suggestedAmount($a);
        $this->resetValidation();
        Flux::modal('finish')->show();
    }

    public function finish(): void
    {
        $this->validate(['finishAmount' => ['required', 'integer', 'min:0', 'max:10000000']], [], ['finishAmount' => 'valor cobrado']);
        $this->guard(function () {
            app(AttendanceService::class)->finish($this->mine($this->finishId), (int) $this->finishAmount);
            Flux::modal('finish')->close();
            Flux::toast(variant: 'success', text: 'Turno finalizado.');
        });
    }

    public function openJoin(): void
    {
        $this->reset('joinName', 'joinPhone', 'joinServices');
        $this->joinBarber = 'first';
        $this->resetValidation();
        Flux::modal('join')->show();
    }

    public function join(): void
    {
        $this->validate([
            'joinName' => ['required', 'string', 'min:2', 'max:100'],
            'joinPhone' => ['nullable', 'regex:/^[0-9 +\-]{7,20}$/'],
            'joinServices' => ['required', 'array', 'min:1'],
        ], ['joinName.required' => 'Escribe el nombre.', 'joinServices.required' => 'Elige al menos un servicio.', 'joinPhone.regex' => 'Número no válido.']);

        $this->guard(function () {
            $barber = $this->joinBarber === 'first' ? null : Barber::findOrFail($this->joinBarber);
            $entry = app(QueueService::class)->join(['name' => trim($this->joinName), 'phone' => $this->joinPhone ?: null], array_map('intval', $this->joinServices), $barber);
            Flux::modal('join')->close();
            Flux::toast(variant: 'success', text: "{$entry->customer->name} quedó en la fila con {$entry->barber->name}.");
        });
    }

    public function openCancel(int $id): void
    {
        $a = $this->mine($id)->load('customer');
        $this->cancelId = $a->id;
        $this->cancelReason = '';
        $this->cancelNotify = (bool) $a->customer->phone;
        Flux::modal('cancel')->show();
    }

    public function cancel(): void
    {
        $this->guard(function () {
            app(AppointmentManager::class)->cancelByBarber($this->mine($this->cancelId), $this->cancelReason, $this->cancelNotify);
            Flux::modal('cancel')->close();
            Flux::toast(variant: 'success', text: 'Cupo liberado.');
        });
    }

    public function openContingency(string $modal): void
    {
        $this->contingencyReason = '';
        $this->postponeMinutes = 30;
        $this->cancelDayWhen = 'today';
        unset($this->cancelDayDate, $this->cancelDayCount);
        $this->resetValidation();
        Flux::modal($modal)->show();
    }

    public function updatedCancelDayWhen(): void
    {
        unset($this->cancelDayDate, $this->cancelDayCount);
    }

    public function pause(): void
    {
        $this->guard(function () {
            app(ContingencyService::class)->pause($this->barber, $this->contingencyReason);
            Flux::modal('pause')->close();
            Flux::toast(text: 'Pausa activada. No entran reservas nuevas.');
        });
    }

    public function resume(): void
    {
        $this->guard(function () {
            $c = $this->contingency;
            if (! $c || $c->type !== ContingencyType::Pause) {
                throw new BookingRuleException('No hay una pausa activa.');
            }
            $r = app(ContingencyService::class)->resume($c);
            Flux::toast(variant: 'success', text: "Pausa reanudada ({$r['minutes']} min). Turnos corridos: {$r['moved']}. Cancelados por falta de tiempo: {$r['canceled']}.");
        });
    }

    public function postpone(): void
    {
        $this->validate(['postponeMinutes' => ['required', 'integer', 'min:5', 'max:480']], [], ['postponeMinutes' => 'retraso']);
        $this->guard(function () {
            $r = app(ContingencyService::class)->postpone($this->barber, (int) $this->postponeMinutes, $this->contingencyReason);
            Flux::modal('postpone')->close();
            Flux::toast(variant: 'success', text: "Turnos pospuestos: {$r['moved']} clientes avisados para confirmar. Cancelados: {$r['canceled']}.");
        });
    }

    public function cancelDay(): void
    {
        $this->guard(function () {
            $r = app(ContingencyService::class)->cancelDay($this->barber, $this->cancelDayDate, $this->contingencyReason);
            Flux::modal('cancel-day')->close();
            Flux::toast(variant: 'success', text: "Día cancelado. Clientes avisados con enlace para reprogramar: {$r['canceled']}.");
        });
    }

    public function openGap(string $start, string $end): void
    {
        $this->guard(function () use ($start, $end) {
            app(GapService::class)->open($this->barber, CarbonImmutable::parse($start), CarbonImmutable::parse($end));
            Flux::toast(variant: 'success', text: 'Hueco abierto en la web.');
        });
    }

    public function closeGap(int $id): void
    {
        $this->guard(function () use ($id) {
            app(GapService::class)->close(GapOpening::where('barber_id', $this->barber->id)->findOrFail($id));
            Flux::toast(text: 'Hueco cerrado.');
        });
    }
}; ?>

<div wire:poll.15s.visible class="mx-auto w-full max-w-3xl space-y-6">
    @if (! $this->barber)
        <div class="rounded-2xl border border-line bg-surface p-6">
            <flux:heading size="lg">Sin perfil de barbero</flux:heading>
            <flux:text class="mt-2">Tu usuario no tiene un perfil de barbero activo. Pídele al administrador que lo cree en Configuración → Barberos.</flux:text>
        </div>
    @else
        @php
            $next = $this->next;
            $money = fn ($n) => '$'.number_format($n, 0, ',', '.');
            $svc = fn ($a) => $a->services->pluck('name')->join(' + ');
        @endphp

        {{-- Encabezado --}}
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <p class="text-sm text-muted">{{ now()->translatedFormat('l j \d\e F') }} · {{ now()->format('g:i a') }}</p>
                <h1 class="text-2xl font-semibold tracking-tight">Hola, {{ $this->barber->name }}</h1>
            </div>
            @if (auth()->user()->isAdmin() && $this->barbers->count() > 1)
                <flux:select wire:model.live="barberId" class="max-w-44" aria-label="Ver el panel de">
                    @foreach ($this->barbers as $b) <flux:select.option value="{{ $b->id }}">{{ $b->name }}</flux:select.option> @endforeach
                </flux:select>
            @endif
        </div>

        <div class="grid grid-cols-3 gap-3">
            <div class="rounded-2xl border border-line bg-surface p-4"><p class="text-xs text-muted">Atendidos hoy</p><p class="text-3xl font-semibold" data-test="stat-count">{{ $this->stats['count'] }}</p></div>
            <div class="rounded-2xl border border-line bg-surface p-4"><p class="text-xs text-muted">Cobrado hoy</p><p class="text-2xl font-semibold text-lime" data-test="stat-amount">{{ $money($this->stats['amount']) }}</p></div>
            <div class="rounded-2xl border border-line bg-surface p-4"><p class="text-xs text-muted">En fila</p><p class="text-3xl font-semibold" data-test="stat-queue">{{ $this->queue->count() }}</p></div>
        </div>

        {{-- Siguiente --}}
        <section class="rounded-2xl border {{ $next['kind'] === 'paused' ? 'border-brick/60' : 'border-lime/40' }} bg-surface p-5 space-y-4" data-test="next" data-kind="{{ $next['kind'] }}">
            @if ($next['kind'] === 'serving')
                @php $a = $next['appointment']; @endphp
                <p class="text-xs font-semibold uppercase tracking-wide text-lime">Atendiendo</p>
                <div>
                    <p class="text-2xl font-semibold">{{ $a->customer->name }}</p>
                    <p class="text-sm text-muted">{{ $svc($a) }} · desde {{ $a->started_at->format('g:i a') }}</p>
                </div>
                <flux:button variant="primary" class="w-full" wire:click="openFinish({{ $a->id }})" data-test="finish">Finalizar</flux:button>
            @elseif ($next['kind'] === 'cita')
                @php $a = $next['appointment']; @endphp
                <p class="text-xs font-semibold uppercase tracking-wide text-lime">Cita de las {{ $a->starts_at->format('g:i a') }}</p>
                <div>
                    <p class="text-2xl font-semibold">{{ $a->customer->name }}</p>
                    <p class="text-sm text-muted">{{ $svc($a) }}</p>
                </div>
                @if ($next['overdue'])
                    <p class="text-lg font-medium" data-test="arrived-question">¿Llegó?</p>
                    <div class="grid grid-cols-2 gap-3">
                        <flux:button variant="primary" wire:click="attend({{ $a->id }})" data-test="attend">Sí, atender</flux:button>
                        <flux:button wire:click="noShow({{ $a->id }})" wire:confirm="¿Marcar que no llegó? Se libera su hora." data-test="no-show">No llegó</flux:button>
                    </div>
                @else
                    <flux:button variant="primary" class="w-full" wire:click="attend({{ $a->id }})" data-test="attend">Atender</flux:button>
                @endif
            @elseif ($next['kind'] === 'fila')
                @php $a = $next['appointment']; @endphp
                <p class="text-xs font-semibold uppercase tracking-wide text-lime">Siguiente de la fila</p>
                <div>
                    <p class="text-2xl font-semibold">{{ $a->customer->name }}</p>
                    <p class="text-sm text-muted">{{ $svc($a) }} · {{ $a->durationMinutes() }} min</p>
                </div>
                <flux:button variant="primary" class="w-full" wire:click="attend({{ $a->id }})" data-test="attend">Atender</flux:button>
            @elseif ($next['kind'] === 'paused')
                <p class="text-xs font-semibold uppercase tracking-wide text-brick">Contingencia</p>
                <p class="text-lg" data-test="paused-message">{{ $next['message'] }}</p>
                @if ($this->contingency?->type === \App\Enums\ContingencyType::Pause)
                    <flux:button class="w-full !bg-brick !text-white" wire:click="resume" data-test="resume">Reanudar</flux:button>
                @endif
            @else
                <p class="text-xs font-semibold uppercase tracking-wide text-muted">Siguiente</p>
                <p class="text-lg" data-test="next-message">{{ $next['message'] }}</p>
            @endif
        </section>

        {{-- Contingencia --}}
        <section class="rounded-2xl border border-brick/40 bg-surface p-4 space-y-3" data-test="contingency">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-brick">Contingencia</h2>
            @if ($this->contingency)
                <p class="text-sm" data-test="contingency-active">
                    @switch($this->contingency->type)
                        @case(\App\Enums\ContingencyType::Pause) Pausa activa desde las {{ $this->contingency->starts_at->format('g:i a') }}. @break
                        @case(\App\Enums\ContingencyType::Postpone) Pospuesto hasta las {{ $this->contingency->ends_at->format('g:i a') }}. @break
                        @default Jornada cancelada.
                    @endswitch
                    @if ($this->contingency->reason) <span class="text-muted">Motivo: {{ $this->contingency->reason }}</span> @endif
                </p>
            @else
                <div class="grid grid-cols-3 gap-2">
                    <flux:button size="sm" class="!border-brick/60 !text-brick" wire:click="openContingency('pause')" data-test="open-pause">Pausar</flux:button>
                    <flux:button size="sm" class="!border-brick/60 !text-brick" wire:click="openContingency('postpone')" data-test="open-postpone">Posponer</flux:button>
                    <flux:button size="sm" class="!border-brick/60 !text-brick" wire:click="openContingency('cancel-day')" data-test="open-cancel-day">Cancelar día</flux:button>
                </div>
            @endif
        </section>

        {{-- Fila --}}
        <section class="space-y-3" data-test="queue">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-muted">Fila</h2>
                <flux:button size="sm" icon="plus" wire:click="openJoin" data-test="join-queue">Anotar en la fila</flux:button>
            </div>
            @forelse ($this->queue as $e)
                @php $a = $e['appointment']; @endphp
                <div wire:key="q-{{ $a->id }}" class="flex items-center gap-3 rounded-2xl border border-line bg-surface p-4">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-full bg-surface-2 font-semibold">{{ $e['position'] }}</span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-medium">{{ $a->customer->name }}</p>
                        <p class="text-sm text-muted">{{ $svc($a) }} · {{ $e['fits_today'] ? 'aprox. '.$e['start']->format('g:i a') : 'no alcanza hoy' }}</p>
                    </div>
                    @if ($next['kind'] === 'none')
                        <flux:button size="sm" wire:click="attend({{ $a->id }})" wire:confirm="¿Atender a {{ $a->customer->name }} aunque no cabe antes de la próxima cita?">Atender igual</flux:button>
                    @endif
                    <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="openCancel({{ $a->id }})" aria-label="Quitar de la fila" />
                </div>
            @empty
                <p class="rounded-2xl border border-dashed border-line p-4 text-sm text-muted">Nadie en la fila.</p>
            @endforelse
        </section>

        {{-- Agenda de hoy --}}
        <section class="space-y-3" data-test="agenda">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-muted">Agenda de hoy</h2>
            @forelse ($this->agenda as $a)
                @php
                    $label = ['agendado' => ['Agendado', 'text-muted'], 'en_atencion' => ['En atención', 'text-lime'], 'completado' => ['Completado', 'text-lime'], 'no_llego' => ['No llegó', 'text-brick'], 'pospuesto' => ['Pospuesto', 'text-muted']][$a->status->value] ?? [$a->status->label(), 'text-muted'];
                @endphp
                <div wire:key="a-{{ $a->id }}" class="flex flex-wrap items-center gap-3 rounded-2xl border border-line bg-surface p-4 {{ in_array($a->status->value, ['completado', 'no_llego']) ? 'opacity-60' : '' }}">
                    <div class="w-16 shrink-0 text-center">
                        <p class="font-semibold">{{ $a->starts_at->format('g:i') }}</p>
                        <p class="text-xs text-muted">{{ $a->starts_at->format('a') }}</p>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-medium">{{ $a->customer->name }} @if ($a->type === \App\Enums\AppointmentType::Queue)<span class="text-xs text-muted">(fila)</span>@endif</p>
                        <p class="text-sm text-muted">{{ $svc($a) }} · <span class="{{ $label[1] }}">{{ $label[0] }}</span>@if ($a->amount_charged !== null) · {{ $money($a->amount_charged) }}@endif</p>
                    </div>
                    @if ($a->status === \App\Enums\AppointmentStatus::Scheduled)
                        <flux:button size="sm" class="w-full sm:w-auto" wire:click="openCancel({{ $a->id }})" data-test="release-{{ $a->id }}">Liberar cupo</flux:button>
                    @endif
                </div>
            @empty
                <p class="rounded-2xl border border-dashed border-line p-4 text-sm text-muted">No hay citas hoy.</p>
            @endforelse
        </section>

        {{-- Huecos --}}
        <section class="space-y-3" data-test="gaps">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-muted">Huecos libres</h2>
            @forelse ($this->gaps as $g)
                <div wire:key="g-{{ $g['start']->timestamp }}" class="flex items-center gap-3 rounded-2xl border {{ $g['opening'] ? 'border-lime/40' : 'border-line' }} bg-surface p-4">
                    <div class="flex-1">
                        <p class="font-medium">{{ $g['start']->format('g:i a') }} – {{ $g['end']->format('g:i a') }}</p>
                        <p class="text-sm text-muted">{{ $g['minutes'] }} min libres{{ $g['opening'] ? ' · abierto en la web'.($g['opening']->is_automatic ? ' (automático)' : '') : '' }}</p>
                    </div>
                    @if ($g['opening'])
                        @php $booked = app(\App\Services\GapService::class)->isBooked($g['opening']); @endphp
                        @if ($booked)
                            <span class="text-sm text-lime">Reservado</span>
                        @else
                            <flux:button size="sm" wire:click="closeGap({{ $g['opening']->id }})" data-test="close-gap">Cerrar</flux:button>
                        @endif
                    @else
                        <flux:button size="sm" variant="primary" wire:click="openGap('{{ $g['start']->toIso8601String() }}', '{{ $g['end']->toIso8601String() }}')" data-test="open-gap">Abrir a la web</flux:button>
                    @endif
                </div>
            @empty
                <p class="rounded-2xl border border-dashed border-line p-4 text-sm text-muted">No hay huecos entre citas.</p>
            @endforelse
        </section>
    @endif

    {{-- Modales --}}
    <flux:modal name="join" class="w-full max-w-md">
        <form wire:submit="join" class="space-y-5">
            <flux:heading size="lg">Anotar en la fila</flux:heading>
            <flux:input wire:model="joinName" label="Nombre" required />
            <flux:input wire:model="joinPhone" label="WhatsApp (opcional)" type="tel" inputmode="numeric" description="Si lo dejas, se le avisa 10 minutos antes de su turno." />
            <flux:checkbox.group wire:model="joinServices" label="Servicios">
                @foreach ($this->services as $s)
                    <flux:checkbox value="{{ $s->id }}" label="{{ $s->name }} · {{ $s->duration_minutes }} min" />
                @endforeach
            </flux:checkbox.group>
            <flux:error name="joinServices" />
            <flux:select wire:model="joinBarber" label="Barbero">
                <flux:select.option value="first">El primero libre</flux:select.option>
                @foreach ($this->barbers as $b) <flux:select.option value="{{ $b->id }}">{{ $b->name }}</flux:select.option> @endforeach
            </flux:select>
            <flux:button type="submit" variant="primary" class="w-full">Anotar</flux:button>
        </form>
    </flux:modal>

    <flux:modal name="finish" class="w-full max-w-sm">
        <form wire:submit="finish" class="space-y-5">
            <flux:heading size="lg">Finalizar</flux:heading>
            <flux:input wire:model="finishAmount" label="Valor cobrado (COP)" type="number" min="0" step="1000" inputmode="numeric" required data-test="finish-amount" />
            <flux:button type="submit" variant="primary" class="w-full" data-test="finish-confirm">Registrar cobro</flux:button>
        </form>
    </flux:modal>

    @if ($this->barber)
    <flux:modal name="pause" class="w-full max-w-sm">
        <form wire:submit="pause" class="space-y-5">
            <flux:heading size="lg">Pausar</flux:heading>
            <flux:text>No entran reservas nuevas mientras estés en pausa. Al reanudar, los turnos se corren aprovechando primero los huecos libres.</flux:text>
            <flux:input wire:model="contingencyReason" label="Motivo (opcional)" />
            <flux:button type="submit" class="w-full !bg-brick !text-white" data-test="pause-confirm">Pausar ahora</flux:button>
        </form>
    </flux:modal>

    <flux:modal name="postpone" class="w-full max-w-sm">
        <form wire:submit="postpone" class="space-y-5">
            <flux:heading size="lg">Posponer</flux:heading>
            <flux:text>Cada cliente afectado recibe la nueva hora y confirma o elige otra con su enlace.</flux:text>
            <flux:select wire:model="postponeMinutes" label="Retraso">
                @foreach ([10, 15, 20, 30, 45, 60, 90, 120] as $m) <flux:select.option value="{{ $m }}">{{ $m }} minutos</flux:select.option> @endforeach
            </flux:select>
            <flux:input wire:model="contingencyReason" label="Motivo (opcional)" />
            <flux:button type="submit" class="w-full !bg-brick !text-white" data-test="postpone-confirm">Posponer turnos</flux:button>
        </form>
    </flux:modal>

    <flux:modal name="cancel-day" class="w-full max-w-sm">
        <form wire:submit="cancelDay" class="space-y-5">
            <flux:heading size="lg">Cancelar el día</flux:heading>
            <flux:radio.group wire:model.live="cancelDayWhen" variant="segmented">
                <flux:radio value="today" label="Hoy" />
                <flux:radio value="tomorrow" label="Mañana" />
            </flux:radio.group>
            <flux:text data-test="cancel-day-count">Se cancelarán <strong>{{ $this->cancelDayCount }}</strong> turnos y a cada cliente se le envía un enlace para reprogramar.</flux:text>
            <flux:input wire:model="contingencyReason" label="Motivo (opcional)" />
            <flux:button type="submit" class="w-full !bg-brick !text-white" wire:confirm="¿Cancelar la jornada? No se puede deshacer." data-test="cancel-day-confirm">Cancelar el día</flux:button>
        </form>
    </flux:modal>

    @endif

    <flux:modal name="cancel" class="w-full max-w-sm">
        <form wire:submit="cancel" class="space-y-5">
            <flux:heading size="lg">Liberar cupo</flux:heading>
            <flux:text>Se cancela este turno y su hora queda libre.</flux:text>
            <flux:input wire:model="cancelReason" label="Motivo (opcional)" />
            <flux:switch wire:model="cancelNotify" label="Avisar al cliente" />
            <flux:button type="submit" variant="primary" class="w-full" data-test="cancel-confirm">Cancelar turno</flux:button>
        </form>
    </flux:modal>
</div>
