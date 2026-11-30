<?php

it('usa español y zona horaria de Bogotá por defecto', function () {
    expect(config('app.locale'))->toBe('es')
        ->and(config('app.timezone'))->toBe('America/Bogota')
        ->and(now()->timezoneName)->toBe('America/Bogota');
});
