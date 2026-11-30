<?php

use App\Services\SettingsService;

it('devuelve los valores por defecto', function () {
    $s = app(SettingsService::class);
    expect($s->get('hueco_libre_minimo'))->toBe(20)
        ->and($s->get('tiempo_limpieza'))->toBe(5)
        ->and($s->get('intervalo_horarios'))->toBe(10)
        ->and($s->get('tolerancia_llegada'))->toBe(10)
        ->and($s->get('anticipacion_maxima'))->toBe(14)
        ->and($s->get('anticipacion_minima'))->toBe(60)
        ->and($s->get('citas_activas_por_telefono'))->toBe(1)
        ->and($s->get('limite_cambio_cliente'))->toBe(120)
        ->and($s->get('avisos_por_cupo'))->toBe(3)
        ->and($s->get('recordatorio_antes'))->toBe(120)
        ->and($s->get('apertura_automatica_huecos'))->toBeNull();
});

it('guarda y lee valores, incluida la desactivación', function () {
    $s = app(SettingsService::class);
    $s->update(['hueco_libre_minimo' => 30, 'apertura_automatica_huecos' => 15]);
    expect($s->get('hueco_libre_minimo'))->toBe(30)->and($s->get('apertura_automatica_huecos'))->toBe(15);

    $s->update(['apertura_automatica_huecos' => '']);
    expect($s->get('apertura_automatica_huecos'))->toBeNull();
});

it('restaura los valores por defecto', function () {
    $s = app(SettingsService::class);
    $s->update(['tiempo_limpieza' => 9]);
    $s->resetToDefaults();
    expect($s->get('tiempo_limpieza'))->toBe(5);
});

it('rechaza reglas desconocidas', function () {
    app(SettingsService::class)->get('inventada');
})->throws(InvalidArgumentException::class);
