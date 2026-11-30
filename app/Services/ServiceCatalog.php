<?php

namespace App\Services;

use App\Models\Service;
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

    public function toggle(Service $service): Service
    {
        $service->update(['is_active' => ! $service->is_active]);

        return $service;
    }
}
