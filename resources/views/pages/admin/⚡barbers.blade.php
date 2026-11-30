<?php

use App\Models\Barber;
use App\Services\BarberManager;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Barberos')] class extends Component {
    public ?int $editingId = null;
    public string $name = '';
    public string $email = '';
    public string $password = '';
    public bool $is_active = true;

    #[Computed]
    public function barbers()
    {
        return Barber::with('user')->orderByDesc('is_active')->orderBy('name')->get();
    }

    public function create(): void
    {
        $this->reset('editingId', 'name', 'email', 'password');
        $this->is_active = true;
        $this->resetValidation();
        Flux::modal('barber-form')->show();
    }

    public function edit(int $id): void
    {
        $barber = Barber::with('user')->findOrFail($id);
        $this->editingId = $barber->id;
        $this->name = $barber->name;
        $this->email = $barber->user?->email ?? '';
        $this->password = '';
        $this->is_active = $barber->is_active;
        $this->resetValidation();
        Flux::modal('barber-form')->show();
    }

    public function save(BarberManager $manager): void
    {
        $barber = $this->editingId ? Barber::findOrFail($this->editingId) : null;
        $data = $this->validate(BarberManager::rules($barber));
        $manager->save($data, $barber);
        unset($this->barbers);
        Flux::modal('barber-form')->close();
        Flux::toast(variant: 'success', text: 'Barbero guardado.');
    }

    public function toggle(int $id, BarberManager $manager): void
    {
        $barber = Barber::findOrFail($id);
        if ($barber->user_id === auth()->id()) {
            Flux::toast(variant: 'danger', text: 'No puedes desactivar tu propio usuario.');

            return;
        }
        $manager->toggle($barber);
        unset($this->barbers);
    }
}; ?>

<section class="w-full max-w-3xl mx-auto space-y-6">
    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Barberos</flux:heading>
            <flux:subheading>Cada barbero tiene su acceso y su horario (hereda el general si no tiene uno propio).</flux:subheading>
        </div>
        <flux:button variant="primary" icon="plus" wire:click="create" data-test="new-barber">Nuevo</flux:button>
    </div>

    <div class="space-y-3">
        @foreach ($this->barbers as $barber)
            <div wire:key="barber-{{ $barber->id }}" class="flex items-center gap-3 rounded-xl border border-cream-dark bg-white/60 p-4 {{ $barber->is_active ? '' : 'opacity-60' }}">
                <div class="flex-1 min-w-0">
                    <div class="font-medium">{{ $barber->name }}
                        @if ($barber->user?->isAdmin()) <flux:badge size="sm" color="orange" class="ms-1">Administrador</flux:badge> @endif
                    </div>
                    <div class="text-sm text-zinc-600 break-words">{{ $barber->user?->email }} · {{ $barber->hasOwnSchedule() ? 'Horario propio' : 'Horario general' }}</div>
                </div>
                <flux:switch :checked="$barber->is_active" wire:click="toggle({{ $barber->id }})" />
                <flux:button size="sm" icon="pencil-square" wire:click="edit({{ $barber->id }})" aria-label="Editar" />
            </div>
        @endforeach
    </div>

    <flux:modal name="barber-form" class="w-full max-w-md">
        <form wire:submit="save" class="space-y-5">
            <flux:heading size="lg">{{ $editingId ? 'Editar barbero' : 'Nuevo barbero' }}</flux:heading>
            <flux:input wire:model="name" label="Nombre" required />
            <flux:input wire:model="email" label="Correo (para iniciar sesión)" type="email" required />
            <flux:input wire:model="password" label="{{ $editingId ? 'Nueva contraseña (opcional)' : 'Contraseña' }}" type="password" :required="! $editingId" viewable />
            <flux:switch wire:model="is_active" label="Activo" />
            <flux:button type="submit" variant="primary" class="w-full">Guardar</flux:button>
        </form>
    </flux:modal>
</section>
