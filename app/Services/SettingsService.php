<?php

namespace App\Services;

use App\Models\Setting;
use InvalidArgumentException;

/**
 * Reglas parametrizables de la barbería, con valores por defecto.
 * Todas son enteros (minutos, días, conteos); apertura_automatica_huecos
 * admite null = desactivada.
 */
class SettingsService
{
    /** Memoria por petición/job (el servicio es scoped): evita escribir caché dentro de transacciones. */
    /** @var array<string, string|null>|null */
    private ?array $stored = null;

    /** @var array<string, array{default: int|null, label: string, unit: string, min: int, nullable?: bool, help?: string}> */
    public const DEFINITIONS = [
        'hueco_libre_minimo' => ['default' => 20, 'label' => 'Hueco libre mínimo entre citas', 'unit' => 'min', 'min' => 0, 'help' => 'Minutos libres entre dos citas del mismo barbero, para quien llega sin reserva.'],
        'tiempo_limpieza' => ['default' => 5, 'label' => 'Tiempo de limpieza', 'unit' => 'min', 'min' => 0, 'help' => 'Se suma después de cada servicio.'],
        'intervalo_horarios' => ['default' => 10, 'label' => 'Intervalo entre horarios', 'unit' => 'min', 'min' => 5, 'help' => 'Cada cuántos minutos se ofrecen horas para reservar.'],
        'tolerancia_llegada' => ['default' => 10, 'label' => 'Tolerancia de llegada', 'unit' => 'min', 'min' => 0, 'help' => 'Pasado este tiempo se pregunta si el cliente llegó.'],
        'anticipacion_maxima' => ['default' => 14, 'label' => 'Anticipación máxima', 'unit' => 'días', 'min' => 1, 'help' => 'Hasta cuántos días adelante se puede reservar.'],
        'anticipacion_minima' => ['default' => 60, 'label' => 'Anticipación mínima', 'unit' => 'min', 'min' => 0, 'help' => 'Con cuánta antelación mínima se puede reservar (60 = 1 hora).'],
        'citas_activas_por_telefono' => ['default' => 1, 'label' => 'Citas activas por teléfono', 'unit' => 'citas', 'min' => 1],
        'limite_cambio_cliente' => ['default' => 120, 'label' => 'Límite para que el cliente cambie o cancele', 'unit' => 'min antes', 'min' => 0, 'help' => 'Minutos antes de la cita (120 = 2 horas).'],
        'avisos_por_cupo' => ['default' => 3, 'label' => 'Avisos por cupo liberado', 'unit' => 'personas', 'min' => 1, 'help' => 'A cuántas personas de la lista de espera se avisa.'],
        'recordatorio_antes' => ['default' => 120, 'label' => 'Recordatorio previo a la cita', 'unit' => 'min antes', 'min' => 15, 'nullable' => true, 'help' => 'Cuánto antes se le recuerda su cita al cliente (120 = 2 horas). Vacío = no enviar recordatorios.'],
        'apertura_automatica_huecos' => ['default' => null, 'label' => 'Apertura automática de huecos', 'unit' => 'min antes', 'min' => 1, 'nullable' => true, 'help' => 'Vacío = desactivada. Si no, el hueco se abre a la web X minutos antes.'],
    ];

    /** @return array<string, int|null> */
    public function all(): array
    {
        $stored = $this->stored ??= Setting::pluck('value', 'key')->all();

        $values = [];
        foreach (self::DEFINITIONS as $key => $def) {
            $values[$key] = array_key_exists($key, $stored)
                ? ($stored[$key] === null || $stored[$key] === '' ? null : (int) $stored[$key])
                : $def['default'];
        }

        return $values;
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, int|null>
     */
    public function only(array $keys): array
    {
        return array_intersect_key($this->all(), array_flip($keys));
    }

    public function get(string $key): ?int
    {
        if (! isset(self::DEFINITIONS[$key])) {
            throw new InvalidArgumentException("Regla desconocida: {$key}");
        }

        return $this->all()[$key];
    }

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        $rules = [];
        foreach (self::DEFINITIONS as $key => $def) {
            $rules[$key] = [($def['nullable'] ?? false) ? 'nullable' : 'required', 'integer', 'min:'.$def['min'], 'max:100000'];
        }

        return $rules;
    }

    /** @param array<string, int|string|null> $values */
    public function update(array $values): void
    {
        foreach (self::DEFINITIONS as $key => $def) {
            if (! array_key_exists($key, $values)) {
                continue;
            }
            $value = $values[$key] === '' ? null : $values[$key];
            Setting::updateOrCreate(['key' => $key], ['value' => $value === null ? null : (string) (int) $value]);
        }

        $this->stored = null;
    }

    public function resetToDefaults(): void
    {
        Setting::whereIn('key', array_keys(self::DEFINITIONS))->delete();
        $this->stored = null;
    }
}
