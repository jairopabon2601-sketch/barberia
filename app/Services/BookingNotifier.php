<?php

namespace App\Services;

use App\Models\Appointment;
use App\Notifications\Notifier;
use Illuminate\Support\Facades\URL;

/** Mensajes al cliente sobre su cita (texto en español + enlace firmado). */
class BookingNotifier
{
    public function __construct(private readonly Notifier $notifier) {}

    /** Enlace firmado para ver, cambiar o cancelar. Vence cuando la cita ya pasó. */
    public function manageUrl(Appointment $appointment): string
    {
        return URL::temporarySignedRoute('booking.show', $appointment->starts_at->copy()->addDay(), ['appointment' => $appointment->id]);
    }

    public function confirmed(Appointment $appointment): void
    {
        $this->send('cita_confirmada', $appointment, 'Hola {name}, tu cita en '.config('app.name').' quedó confirmada para {when} ({services}). Para cambiarla o cancelarla: {url}');
    }

    public function rescheduled(Appointment $appointment): void
    {
        $this->send('cita_cambiada', $appointment, 'Hola {name}, tu cita cambió para {when} ({services}). Detalles: {url}');
    }

    public function canceled(Appointment $appointment): void
    {
        $this->send('cita_cancelada', $appointment, 'Hola {name}, tu cita del {when} fue cancelada. Cuando quieras, reserva de nuevo en '.url('/').'.');
    }

    private function send(string $type, Appointment $appointment, string $template): void
    {
        $appointment->loadMissing('customer', 'services');

        $message = strtr($template, [
            '{name}' => $appointment->customer->name,
            '{when}' => $this->when($appointment),
            '{services}' => $appointment->services->pluck('name')->join(', '),
            '{url}' => $this->manageUrl($appointment),
        ]);

        $this->notifier->send($type, $appointment->customer->phone, $message, $appointment);
    }

    private function when(Appointment $appointment): string
    {
        return $appointment->starts_at->translatedFormat('l j \d\e F \a \l\a\s g:i a');
    }
}
