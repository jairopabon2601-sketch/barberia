<?php

use App\Models\Service;
use App\Services\ServiceCatalog;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Servicios')] class extends Component {
    public ?int $editingId = null;
    public string $name = '';
    public $duration_minutes = 20;
    public $price = 0;
    public bool $is_active = true;

    #[Computed]
    public function services()
    {
        return Service::orderByDesc('is_active')->orderBy('name')->get();
    }

    public function create(): void
    {
        $this->reset('editingId', 'name');
        $this->duration_minutes = 20;
        $this->price = 0;
        $this->is_active = true;
        $this->resetValidation();
        Flux::modal('service-form')->show();
    }

    public function edit(int $id): void
    {
        $service = Service::findOrFail($id);
        $this->editingId = $service->id;
        $this->name = $service->name;
        $this->duration_minutes = $service->duration_minutes;
        $this->price = $service->price;
        $this->is_active = $service->is_active;
        $this->resetValidation();
        Flux::modal('service-form')->show();
    }

    public function save(ServiceCatalog $catalog): void
    {
        $data = $this->validate(ServiceCatalog::rules($this->editingId));
        $catalog->save($data, $this->editingId ? Service::findOrFail($this->editingId) : null);
        unset($this->services);
        Flux::modal('service-form')->close();
        Flux::toast(variant: 'success', text: 'Servicio guardado.');
    }

    public function toggle(int $id, ServiceCatalog $catalog): void
    {
        $catalog->toggle(Service::findOrFail($id));
        unset($this->services);
    }
}; ?>

<section class="w-full max-w-3xl mx-auto space-y-6">
    <div class="flex items-center justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">Servicios</flux:heading>
            <flux:subheading>Duración y precio de cada servicio. Los inactivos no se ofrecen al reservar.</flux:subheading>
        </div>
        <flux:button variant="primary" icon="plus" wire:click="create" data-test="new-service">Nuevo</flux:button>
    </div>

    <div class="space-y-3">
        @foreach ($this->services as $service)
            <div wire:key="service-{{ $service->id }}" class="flex items-center gap-3 rounded-xl border border-cream-dark bg-white/60 p-4 {{ $service->is_active ? '' : 'opacity-60' }}">
                <div class="flex-1 min-w-0">
                    <div class="font-medium truncate">{{ $service->name }}</div>
                    <div class="text-sm text-zinc-600">{{ $service->duration_minutes }} min · <span class="text-copper-dark font-medium">${{ number_format($service->price, 0, ',', '.') }}</span></div>
                </div>
                <flux:switch :checked="$service->is_active" wire:click="toggle({{ $service->id }})" />
                <flux:button size="sm" icon="pencil-square" wire:click="edit({{ $service->id }})" aria-label="Editar" />
            </div>
        @endforeach
    </div>

    <flux:modal name="service-form" class="w-full max-w-md">
        <form wire:submit="save" class="space-y-5">
            <flux:heading size="lg">{{ $editingId ? 'Editar servicio' : 'Nuevo servicio' }}</flux:heading>
            <flux:input wire:model="name" label="Nombre" required />
            <div class="grid grid-cols-2 gap-4">
                <flux:input wire:model="duration_minutes" label="Duración (min)" type="number" min="5" step="5" required />
                <flux:input wire:model="price" label="Precio (COP)" type="number" min="0" step="1000" required />
            </div>
            <flux:switch wire:model="is_active" label="Activo" />
            <flux:button type="submit" variant="primary" class="w-full">Guardar</flux:button>
        </form>
    </flux:modal>
</section>
