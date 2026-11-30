<?php

use Illuminate\Support\Facades\Route;

Route::livewire('/', 'pages::booking')->name('home');
Route::livewire('reserva/{appointment}', 'pages::booking-manage')->middleware('signed')->name('booking.show');

Route::middleware(['auth', 'role:admin,barbero'])->group(function () {
    Route::livewire('dashboard', 'pages::panel')->name('dashboard');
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
