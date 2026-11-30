<?php

use Illuminate\Support\Facades\Route;

Route::get('manifest.webmanifest', function () {
    return response()->json([
        'name' => config('app.name'),
        'short_name' => config('app.name'),
        'description' => 'Reserva tu turno en la barbería o gestiona tu fila y tu agenda.',
        'id' => '/',
        'start_url' => '/?source=pwa',
        'scope' => '/',
        'display' => 'standalone',
        'orientation' => 'portrait',
        'lang' => 'es',
        'background_color' => '#0a0c0b',
        'theme_color' => '#0a0c0b',
        'icons' => [
            ['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/icons/icon-maskable-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ],
        'shortcuts' => [
            ['name' => 'Reservar turno', 'url' => '/'],
            ['name' => 'Panel del barbero', 'url' => '/dashboard'],
        ],
    ])->header('Content-Type', 'application/manifest+json')->header('Cache-Control', 'public, max-age=3600');
})->name('manifest');

Route::livewire('/', 'pages::booking')->name('home');
Route::livewire('reserva/{appointment}', 'pages::booking-manage')->middleware('signed')->name('booking.show');

Route::middleware(['auth', 'role:admin,barbero'])->group(function () {
    Route::livewire('dashboard', 'pages::panel')->name('dashboard');
    Route::livewire('calendario', 'pages::calendar')->name('calendar');
});

require __DIR__.'/settings.php';

Route::middleware(['auth', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::livewire('servicios', 'pages::admin.services')->name('services');
    Route::livewire('barberos', 'pages::admin.barbers')->name('barbers');
    Route::livewire('horarios', 'pages::admin.schedules')->name('schedules');
    Route::livewire('reglas', 'pages::admin.rules')->name('rules');
    Route::livewire('mensajes', 'pages::admin.messages')->name('messages');
});

Route::livewire('lista-espera/{entry}', 'pages::waitlist-claim')->middleware('signed')->name('waitlist.claim');
