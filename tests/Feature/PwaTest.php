<?php

use App\Models\User;

it('sirve un manifest instalable con el nombre de la app', function () {
    $r = $this->get('/manifest.webmanifest')->assertOk();
    expect($r->headers->get('Content-Type'))->toStartWith('application/manifest+json');

    $m = $r->json();
    expect($m['name'])->toBe(config('app.name'))->and($m['display'])->toBe('standalone')->and($m['start_url'])->toStartWith('/')
        ->and($m['scope'])->toBe('/')->and($m['lang'])->toBe('es')->and($m['theme_color'])->toBe('#0a0c0b')->and($m['background_color'])->toBe('#0a0c0b');
});

it('declara los íconos que exige Chrome (192, 512 y maskable) y existen con ese tamaño', function () {
    $icons = collect($this->getJson('/manifest.webmanifest')->json('icons'));

    expect($icons->pluck('sizes')->all())->toContain('192x192', '512x512')
        ->and($icons->pluck('purpose')->all())->toContain('any', 'maskable');

    foreach ($icons as $icon) {
        $path = public_path(ltrim($icon['src'], '/'));
        expect(file_exists($path))->toBeTrue("falta {$icon['src']}");
        [$w, $h, $type] = getimagesize($path);
        expect("{$w}x{$h}")->toBe($icon['sizes'])->and($type)->toBe(IMAGETYPE_PNG);
    }
});

it('tiene ícono para iOS de 180x180', function () {
    [$w, $h] = getimagesize(public_path('apple-touch-icon.png'));
    expect([$w, $h])->toBe([180, 180]);
});

it('enlaza el manifest y define el color del tema en todas las páginas', function (string $url, bool $auth) {
    if ($auth) {
        $this->actingAs(User::factory()->create());
    }
    $this->get($url)->assertOk()
        ->assertSee('rel="manifest"', false)->assertSee('/manifest.webmanifest', false)
        ->assertSee('name="theme-color" content="#0a0c0b"', false)->assertSee('apple-mobile-web-app-capable', false);
})->with([
    'reserva pública' => ['/', false],
    'login' => ['/login', false],
    'panel' => ['/dashboard', true],
]);

it('el service worker no guarda páginas ni toca Livewire ni la API', function () {
    $sw = file_get_contents(public_path('sw.js'));

    expect($sw)->toContain("const VERSION = 'v1'")->toContain("request.mode === 'navigate'")->toContain('OFFLINE_URL')
        ->toContain("request.method !== 'GET'")->toContain('/build/assets/')
        ->not->toContain("cache.put(request, copy)\n    }\n    return fetch"); // las navegaciones nunca se guardan
    // la caché solo se escribe en la rama de estáticos versionados
    expect(substr_count($sw, 'cache.put('))->toBe(1);
    expect($sw)->not->toContain('/livewire')->not->toContain('/api');
});

it('existe la página sin conexión y se precarga', function () {
    $html = file_get_contents(public_path('offline.html'));
    expect($html)->toContain('Sin conexión')->toContain('lang="es"');
    expect(file_get_contents(public_path('sw.js')))->toContain('/offline.html');
});

it('registra el service worker desde el JS de la app', function () {
    $js = file_get_contents(resource_path('js/app.js'));
    expect($js)->toContain("navigator.serviceWorker.register('/sw.js'")->toContain('beforeinstallprompt');
});

it('muestra el botón de instalar oculto hasta que el navegador lo permita', function () {
    $this->get('/')->assertSee('data-install-app hidden', false)->assertSee('Instalar app');
});
