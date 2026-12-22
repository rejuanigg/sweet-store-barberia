<?php

namespace App\Console\Commands;

use App\Models\Appointment;
use App\Notifications\AppointmentNotice;
use Illuminate\Console\Command;

class SendAppointmentReminders extends Command
{
    /** Minutos de anticipación del recordatorio. */
    public const LEAD_MINUTES = 15;

    protected $signature = 'appointments:send-reminders';
    protected $description = 'Avisa a los clientes cuyo turno confirmado empieza en pocos minutos';

    public function handle(): int
    {
        $sent = 0;

        Appointment::query()
            ->with(['client', 'barber'])
            ->where('status', 'confirmed')
            ->whereNull('reminder_sent_at')
            ->whereBetween('starts_at', [now(), now()->addMinutes(self::LEAD_MINUTES)])
            ->each(function (Appointment $appointment) use (&$sent) {
                $appointment->client->notify(new AppointmentNotice($appointment, 'reminder'));
                $appointment->forceFill(['reminder_sent_at' => now()])->saveQuietly();
                $sent++;
            });

        $this->info("Recordatorios enviados: $sent");

        return self::SUCCESS;
    }
}
