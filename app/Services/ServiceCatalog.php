<?php

namespace App\Services;

use App\Exceptions\BookingRuleException;
use App\Models\Service;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class ServiceCatalog
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(?int $ignoreId = null): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('services', 'name')->ignore($ignoreId)],
            'duration_minutes' => ['required', 'integer', 'min:5', 'max:480'],
            'price' => ['required', 'integer', 'min:0', 'max:10000000'],
            'is_active' => ['boolean'],
        ];
    }

    /** @param array{name: string, duration_minutes: int, price: int, is_active?: bool} $data */
    public function save(array $data, ?Service $service = null): Service
    {
        $service ??= new Service;
        $service->fill($data)->save();

        return $service;
    }

    /**
     * Servicios activos elegidos (sin repetir). Falla si alguno no existe o está inactivo.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Service>
     */
    public function selection(array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $services = Service::active()->whereIn('id', $ids)->get();
        if ($ids === [] || $services->count() !== count($ids)) {
            throw new BookingRuleException('Elige servicios válidos y activos.');
        }

        return $services;
    }

    public function toggle(Service $service): Service
    {
        $service->update(['is_active' => ! $service->is_active]);

        return $service;
    }
}
