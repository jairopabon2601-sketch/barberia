<?php

namespace App\Services;

use App\Models\Appointment;
use App\Notifications\Notifier;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\URL;

/**
 * Mensajes al cliente sobre su cita (texto en español + enlace firmado).
 *
 * Las variables de cada texto ({name}, {when}...) se mandan también, en el
 * orden en que aparecen, como variables {{1}}, {{2}}... de la plantilla de
 * WhatsApp del mismo tipo. Si cambias el orden aquí, cámbialo en la plantilla.
 */
class BookingNotifier
{
    public function __construct(private readonly Notifier $notifier) {}

    /** Enlace firmado para ver, cambiar o cancelar. Vence cuando la cita ya pasó. */
    public function manageUrl(Appointment $appointment, ?CarbonInterface $expires = null): string
    {
        return URL::temporarySignedRoute('booking.show', $expires ?? $appointment->starts_at->copy()->addDay(), ['appointment' => $appointment->id]);
    }

    /** Enlace para quien debe elegir o confirmar una hora tras una contingencia: dura toda la ventana de reserva. */
    private function longUrl(Appointment $appointment): string
    {
        $days = app(SettingsService::class)->get('anticipacion_maxima');

        return $this->manageUrl($appointment, max($appointment->starts_at->copy()->addDay(), now()->addDays($days)));
    }

    /** Recordatorio previo con enlace para cancelar o cambiar. */
    public function reminder(Appointment $appointment): void
    {
        $this->send('cita_recordatorio', $appointment, 'Hola {name}, te recordamos tu cita en '.config('app.name').': {when} ({services}). Si no puedes venir, cancélala o cámbiala aquí para liberar el cupo: {url}');
    }

    /**
     * Enlaces firmados de la API pública para gestionar una cita (la app agrega
     * `&date=YYYY-MM-DD` al de `slots`; el resto va con cuerpo JSON).
     *
     * @return array<string, string>
     */
    public function apiLinks(Appointment $appointment): array
    {
        $days = app(SettingsService::class)->get('anticipacion_maxima');
        $expires = max($appointment->starts_at->copy()->addDay(), now()->addDays($days));
        $sign = fn (string $route) => URL::temporarySignedRoute("api.v1.bookings.$route", $expires, ['appointment' => $appointment->id]);

        return ['show' => $sign('show'), 'slots' => $sign('slots'), 'reschedule' => $sign('reschedule'), 'cancel' => $sign('cancel'), 'confirm' => $sign('confirm'), 'rebook' => $sign('rebook'), 'web' => $this->manageUrl($appointment)];
    }

    /** La pausa terminó y su cita se corrió (sin pedir confirmación). */
    public function shifted(Appointment $appointment, CarbonInterface $oldStart): void
    {
        $this->send('cita_corrida', $appointment, 'Hola {name}, por un imprevisto tu cita se corrió: ahora es a las {when} (antes {old}). Detalles: {url}', $this->longUrl($appointment), $oldStart);
    }

    /** Hora propuesta tras posponer: el cliente confirma o elige otra. */
    public function postponed(Appointment $appointment, CarbonInterface $oldStart): void
    {
        $this->send('cita_pospuesta', $appointment, 'Hola {name}, el barbero tuvo un imprevisto y tu turno pasó de las {old} a {when}. ¿Te sirve? Confirma o elige otra hora aquí: {url}', $this->longUrl($appointment), $oldStart);
    }

    /** Se canceló su turno por contingencia: enlace para reprogramar. */
    public function dayCanceled(Appointment $appointment): void
    {
        $this->send('cita_cancelada_contingencia', $appointment, 'Hola {name}, lamentamos avisarte que no podremos atender tu turno de {when}. Elige una nueva hora aquí: {url}', $this->longUrl($appointment));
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
        $this->send('cita_cancelada', $appointment, 'Hola {name}, tu cita del {when} fue cancelada. Cuando quieras, reserva de nuevo en {url}.', url('/'));
    }

    private function send(string $type, Appointment $appointment, string $template, ?string $url = null, ?CarbonInterface $oldStart = null): void
    {
        $appointment->loadMissing('customer', 'services');

        $values = [
            '{name}' => $appointment->customer->name,
            '{when}' => $this->when($appointment),
            '{services}' => $appointment->services->pluck('name')->join(', '),
            '{url}' => $url ?? $this->manageUrl($appointment),
            '{old}' => $oldStart?->format('g:i a') ?? '',
        ];

        $this->notifier->send($type, $appointment->customer->phone, strtr($template, $values), $appointment, self::params($template, $values));
    }

    /**
     * Valores de las variables en el orden en que aparecen en el texto.
     *
     * @param  array<string, string>  $values
     * @return list<string>
     */
    private static function params(string $template, array $values): array
    {
        preg_match_all('/\{[a-z]+\}/', $template, $matches);

        return array_values(array_map(fn (string $key) => (string) ($values[$key] ?? ''), $matches[0]));
    }

    private function when(Appointment $appointment): string
    {
        return $appointment->starts_at->translatedFormat('l j \d\e F \a \l\a\s g:i a');
    }
}
