<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentType;
use App\Models\Appointment;
use App\Models\NotificationLog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Recordatorio previo a cada cita reservada (una sola vez por cita). */
class ReminderService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly BookingNotifier $notifier,
    ) {}

    /** Envía los recordatorios que ya tocan. Devuelve cuántos. */
    public function sendDue(?CarbonInterface $now = null): int
    {
        $minutes = $this->settings->get('recordatorio_antes');
        if ($minutes === null) {
            return 0;
        }
        $now = CarbonImmutable::instance($now ?? now());
        $sent = 0;

        $due = Appointment::with(['customer', 'services'])
            ->where('type', AppointmentType::Booking->value)
            ->where('status', AppointmentStatus::Scheduled->value)
            ->where('starts_at', '>', $now)
            ->where('starts_at', '<=', $now->addMinutes($minutes))
            ->whereHas('customer', fn ($q) => $q->whereNotNull('phone'))
            ->get();

        foreach ($due as $a) {
            // Si reservó con menos antelación que el recordatorio, la confirmación ya hizo ese trabajo.
            if (CarbonImmutable::instance($a->created_at) >= CarbonImmutable::instance($a->starts_at)->subMinutes($minutes)) {
                continue;
            }
            if (NotificationLog::where('appointment_id', $a->id)->where('type', 'cita_recordatorio')->exists()) {
                continue;
            }
            $this->notifier->reminder($a);
            $sent++;
        }

        return $sent;
    }
}
