<?php

use App\Services\SettingsService;
use Flux\Flux;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Reglas')] class extends Component {
    public array $values = [];

    public function mount(SettingsService $settings): void
    {
        $this->values = $settings->all();
    }

    public function save(SettingsService $settings): void
    {
        $rules = collect(SettingsService::rules())->mapWithKeys(fn ($r, $k) => ["values.$k" => $r])->all();
        $validated = $this->validate($rules);
        $settings->update($validated['values']);
        Flux::toast(variant: 'success', text: 'Reglas guardadas.');
    }

    public function restore(SettingsService $settings): void
    {
        $settings->resetToDefaults();
        $this->values = $settings->all();
        Flux::toast(variant: 'success', text: 'Valores por defecto restaurados.');
    }
}; ?>

<section class="w-full max-w-3xl mx-auto space-y-6">
    <div>
        <flux:heading size="xl" level="1">Reglas de la barbería</flux:heading>
        <flux:subheading>Estas reglas controlan la disponibilidad y la reserva.</flux:subheading>
    </div>

    <form wire:submit="save" class="space-y-4">
        @foreach (\App\Services\SettingsService::DEFINITIONS as $key => $def)
            <div wire:key="rule-{{ $key }}" class="rounded-xl border border-cream-dark bg-white/60 p-4">
                <flux:field>
                    <flux:label>{{ $def['label'] }}</flux:label>
                    <flux:input.group>
                        <flux:input type="number" wire:model="values.{{ $key }}" min="{{ $def['min'] }}" :placeholder="($def['nullable'] ?? false) ? 'Desactivada' : ''" />
                        <flux:input.group.suffix>{{ $def['unit'] }}</flux:input.group.suffix>
                    </flux:input.group>
                    @isset($def['help']) <flux:description>{{ $def['help'] }}</flux:description> @endisset
                    <flux:error name="values.{{ $key }}" />
                </flux:field>
            </div>
        @endforeach

        <div class="flex flex-wrap gap-3">
            <flux:button type="submit" variant="primary" class="flex-1">Guardar reglas</flux:button>
            <flux:button type="button" wire:click="restore" wire:confirm="¿Restaurar todos los valores por defecto?">Restaurar</flux:button>
        </div>
    </form>
</section>
