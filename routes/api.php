<?php

use App\Http\Controllers\Api\V1;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 — /api/v1
|--------------------------------------------------------------------------
| Pública (sin cuenta): catálogo, disponibilidad, reserva, lista de espera y
| gestión de una cita con enlaces firmados. Personal (token Sanctum): panel del
| barbero, fila, huecos y contingencias. Administración: solo rol admin.
| Toda la lógica vive en los servicios de app/Services.
*/
Route::prefix('v1')->name('api.v1.')->group(function () {
    // --- Pública ---
    Route::middleware('throttle:60,1')->group(function () {
        Route::get('services', [V1\CatalogController::class, 'services'])->name('services');
        Route::get('rules', [V1\CatalogController::class, 'rules'])->name('rules');
        Route::get('availability/dates', [V1\AvailabilityController::class, 'dates'])->name('availability.dates');
        Route::get('availability/slots', [V1\AvailabilityController::class, 'slots'])->name('availability.slots');
    });

    Route::middleware('throttle:10,1')->group(function () {
        Route::post('bookings', [V1\BookingController::class, 'store'])->name('bookings.store');
        Route::post('waitlist', [V1\WaitlistController::class, 'store'])->name('waitlist.store');
    });

    // Gestión de una cita con enlace firmado (el de `links` de la respuesta de reservar)
    Route::prefix('bookings/{appointment}')->name('bookings.')->middleware('throttle:30,1')->group(function () {
        Route::get('/', [V1\ManageBookingController::class, 'show'])->middleware('api.signed')->name('show');
        Route::get('slots', [V1\ManageBookingController::class, 'slots'])->middleware('api.signed:date')->name('slots');
        Route::post('reschedule', [V1\ManageBookingController::class, 'reschedule'])->middleware('api.signed')->name('reschedule');
        Route::post('cancel', [V1\ManageBookingController::class, 'cancel'])->middleware('api.signed')->name('cancel');
        Route::post('confirm', [V1\ManageBookingController::class, 'confirm'])->middleware('api.signed')->name('confirm');
        Route::post('rebook', [V1\ManageBookingController::class, 'rebook'])->middleware('api.signed')->name('rebook');
    });

    // --- Autenticación ---
    Route::post('auth/login', [V1\AuthController::class, 'login'])->name('auth.login');

    // --- Personal (admin y barbero) ---
    Route::middleware(['auth:sanctum', 'role:admin,barbero'])->group(function () {
        Route::get('auth/me', [V1\AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [V1\AuthController::class, 'logout'])->name('auth.logout');

        Route::get('panel', [V1\PanelController::class, 'show'])->name('panel');
        Route::get('barbers', [V1\PanelController::class, 'barbers'])->name('barbers');
        Route::get('calendar', [V1\CalendarController::class, 'show'])->name('calendar');

        Route::post('appointments/{appointment}/attend', [V1\AppointmentActionController::class, 'attend'])->name('appointments.attend');
        Route::post('appointments/{appointment}/finish', [V1\AppointmentActionController::class, 'finish'])->name('appointments.finish');
        Route::post('appointments/{appointment}/no-show', [V1\AppointmentActionController::class, 'noShow'])->name('appointments.no-show');
        Route::get('appointments/{appointment}/slots', [V1\AppointmentActionController::class, 'slots'])->name('appointments.slots');
        Route::post('appointments/{appointment}/move', [V1\AppointmentActionController::class, 'move'])->name('appointments.move');
        Route::post('appointments/{appointment}/cancel', [V1\AppointmentActionController::class, 'cancel'])->name('appointments.cancel');

        Route::post('queue', [V1\QueueController::class, 'store'])->name('queue.store');

        Route::post('gaps', [V1\GapController::class, 'store'])->name('gaps.store');
        Route::delete('gaps/{opening}', [V1\GapController::class, 'destroy'])->name('gaps.destroy');

        Route::get('contingencies/active', [V1\ContingencyController::class, 'active'])->name('contingencies.active');
        Route::post('contingencies/pause', [V1\ContingencyController::class, 'pause'])->name('contingencies.pause');
        Route::post('contingencies/resume', [V1\ContingencyController::class, 'resume'])->name('contingencies.resume');
        Route::post('contingencies/postpone', [V1\ContingencyController::class, 'postpone'])->name('contingencies.postpone');
        Route::post('contingencies/cancel-day', [V1\ContingencyController::class, 'cancelDay'])->name('contingencies.cancel-day');
    });

    // --- Administración ---
    Route::middleware(['auth:sanctum', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
        Route::get('services', [V1\Admin\ServiceController::class, 'index'])->name('services.index');
        Route::post('services', [V1\Admin\ServiceController::class, 'store'])->name('services.store');
        Route::put('services/{service}', [V1\Admin\ServiceController::class, 'update'])->name('services.update');
        Route::post('services/{service}/toggle', [V1\Admin\ServiceController::class, 'toggle'])->name('services.toggle');

        Route::get('barbers', [V1\Admin\BarberController::class, 'index'])->name('barbers.index');
        Route::post('barbers', [V1\Admin\BarberController::class, 'store'])->name('barbers.store');
        Route::put('barbers/{barber}', [V1\Admin\BarberController::class, 'update'])->name('barbers.update');
        Route::post('barbers/{barber}/toggle', [V1\Admin\BarberController::class, 'toggle'])->name('barbers.toggle');

        Route::get('schedule', [V1\Admin\ScheduleController::class, 'show'])->name('schedule.show');
        Route::put('schedule', [V1\Admin\ScheduleController::class, 'update'])->name('schedule.update');
        Route::get('barbers/{barber}/schedule', [V1\Admin\ScheduleController::class, 'show'])->name('barbers.schedule.show');
        Route::put('barbers/{barber}/schedule', [V1\Admin\ScheduleController::class, 'update'])->name('barbers.schedule.update');
        Route::delete('barbers/{barber}/schedule', [V1\Admin\ScheduleController::class, 'inherit'])->name('barbers.schedule.inherit');

        Route::get('settings', [V1\Admin\SettingsController::class, 'show'])->name('settings.show');
        Route::put('settings', [V1\Admin\SettingsController::class, 'update'])->name('settings.update');
    });
});
