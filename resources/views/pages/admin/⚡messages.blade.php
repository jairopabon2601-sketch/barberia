<?php

use App\Jobs\SendNotification;
use App\Models\NotificationLog;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Mensajes')] class extends Component {
    public string $filter = 'all'; // all | fallido | pendiente | enviado

    #[Computed]
    public function logs()
    {
        return NotificationLog::query()
            ->when($this->filter !== 'all', fn ($q) => $q->where('status', $this->filter))
            ->latest('id')->limit(100)->get();
    }

    #[Computed]
    public function failedCount(): int
    {
        return NotificationLog::where('status', 'fallido')->count();
    }

    public function retry(int $id): void
    {
        $log = NotificationLog::where('status', 'fallido')->findOrFail($id);
        $log->update(['status' => 'pendiente', 'error' => null]);
        SendNotification::dispatch($log->id);
        unset($this->logs, $this->failedCount);
        Flux::toast(text: 'Reintentando el envío.');
    }
}; ?>

<section class="w-full max-w-3xl mx-auto space-y-6" wire:poll.20s>
    <div>
        <flux:heading size="xl" level="1">Mensajes a clientes</flux:heading>
        <flux:subheading>Canal activo: <strong>{{ config('notifications.driver') }}</strong>. Aquí ves cada mensaje y si salió bien.</flux:subheading>
    </div>

    <flux:radio.group wire:model.live="filter" variant="segmented">
        <flux:radio value="all" label="Todos" />
        <flux:radio value="fallido" label="Fallidos ({{ $this->failedCount }})" />
        <flux:radio value="pendiente" label="Pendientes" />
        <flux:radio value="enviado" label="Enviados" />
    </flux:radio.group>

    <div class="space-y-3">
        @forelse ($this->logs as $log)
            <div wire:key="log-{{ $log->id }}" class="rounded-2xl border {{ $log->status === 'fallido' ? 'border-brick/60' : 'border-line' }} bg-surface p-4 space-y-2">
                <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                    <span class="font-medium">{{ $log->recipient }} · <span class="text-muted">{{ $log->type }}</span></span>
                    <span class="{{ ['enviado' => 'text-lime', 'fallido' => 'text-brick', 'pendiente' => 'text-muted'][$log->status] ?? 'text-muted' }}">{{ ucfirst($log->status) }}</span>
                </div>
                <p class="text-sm text-muted break-words">{{ $log->message }}</p>
                <div class="flex items-center justify-between gap-2 text-xs text-muted">
                    <span>{{ $log->created_at->translatedFormat('j M, g:i a') }} · {{ $log->channel }}</span>
                    @if ($log->status === 'fallido')
                        <flux:button size="xs" wire:click="retry({{ $log->id }})" data-test="retry-{{ $log->id }}">Reintentar</flux:button>
                    @endif
                </div>
                @if ($log->error) <p class="text-xs text-brick break-words">{{ $log->error }}</p> @endif
            </div>
        @empty
            <p class="rounded-2xl border border-dashed border-line p-4 text-sm text-muted">No hay mensajes.</p>
        @endforelse
    </div>
</section>
