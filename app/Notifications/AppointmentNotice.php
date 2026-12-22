<?php

namespace App\Notifications;

use App\Models\Appointment;
use App\Notifications\Channels\TwilioChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Un único aviso para todo el ciclo de vida de un turno.
 *
 * Siempre se guarda en la base de datos y se emite en tiempo real; email, push,
 * WhatsApp y SMS dependen de las preferencias del usuario. WhatsApp/SMS (de pago)
 * solo se usan para los avisos que no se pueden perder.
 */
class AppointmentNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public const KINDS = [
        'requested',          // → barbero: nueva solicitud
        'confirmed',          // → cliente
        'started',            // → cliente: te toca
        'duration_changed',   // → cliente: cambió la estimación
        'rescheduled',        // → cliente: el turno se corrió
        'reminder',           // → cliente: falta poco
        'cancelled_by_shop',  // → cliente
        'cancelled_by_client',// → barbero
        'no_show',            // → cliente
    ];

    /** Avisos que justifican un mensaje de pago (WhatsApp / SMS). */
    private const CRITICAL = ['confirmed', 'rescheduled', 'reminder', 'cancelled_by_shop', 'started'];

    public function __construct(
        public Appointment $appointment,
        public string $kind,
        public array $extra = [],
    ) {
        // No enviar nada si la transacción que lo originó hace rollback.
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        $prefs = $notifiable->notificationPreferences();
        $channels = ['database', 'broadcast'];

        if ($prefs['email'] && $notifiable->email) {
            $channels[] = 'mail';
        }
        if ($prefs['push'] && $notifiable->pushSubscriptions()->exists()) {
            $channels[] = WebPushChannel::class;
        }
        if ($this->twilioMode($notifiable)) {
            $channels[] = TwilioChannel::class;
        }

        return $channels;
    }

    private function twilioMode(object $notifiable): ?string
    {
        if (! $notifiable->phone || ! in_array($this->kind, self::CRITICAL, true)) {
            return null;
        }

        $prefs = $notifiable->notificationPreferences();

        foreach (['whatsapp', 'sms'] as $mode) {
            if ($prefs[$mode] && TwilioChannel::isConfigured($mode)) {
                return $mode;   // WhatsApp tiene prioridad sobre SMS
            }
        }

        return null;
    }

    public function title(): string
    {
        return match ($this->kind) {
            'requested' => 'Nueva solicitud de turno',
            'confirmed' => 'Turno confirmado',
            'started' => '¡Es tu turno!',
            'duration_changed' => 'Cambió la duración de tu turno',
            'rescheduled' => 'Tu turno se corrió',
            'reminder' => 'Tu turno es pronto',
            'cancelled_by_shop' => 'Turno cancelado',
            'cancelled_by_client' => 'Un cliente canceló su turno',
            'no_show' => 'Turno marcado como ausente',
        };
    }

    public function body(): string
    {
        $a = $this->appointment;
        $at = $this->time($a->starts_at);
        $barber = $a->barber?->name ?? 'tu barbero';
        $client = $a->client?->name ?? 'Un cliente';

        return match ($this->kind) {
            'requested' => "$client pidió turno para el {$this->day($a->starts_at)} a las $at.",
            'confirmed' => "$barber confirmó tu turno del {$this->day($a->starts_at)} a las $at en {$a->shop->name} (aprox. {$a->duration_minutes} min).",
            'started' => "$barber ya te está esperando.",
            'duration_changed' => "Tu turno ahora dura aprox. {$a->duration_minutes} min y termina a las {$this->time($a->ends_at)}.",
            'rescheduled' => "Tu turno pasó de las {$this->extra['previous_time']} a las $at porque el anterior se extendió.",
            'reminder' => "Tu turno con $barber es a las $at en {$a->shop->name}.",
            'cancelled_by_shop' => "$barber canceló tu turno del {$this->day($a->starts_at)} a las $at.",
            'cancelled_by_client' => "$client canceló su turno del {$this->day($a->starts_at)} a las $at.",
            'no_show' => "Tu turno de las $at fue marcado como ausente.",
        };
    }

    /** Datos que reciben la base de datos y el canal en tiempo real. */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'title' => $this->title(),
            'body' => $this->body(),
            'appointment_id' => $this->appointment->id,
            'starts_at' => $this->appointment->starts_at->toIso8601String(),
        ];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage($this->toArray($notifiable));
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title())
            ->greeting("Hola {$notifiable->name}")
            ->line($this->body());
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($this->title())
            ->body($this->body())
            ->tag("appointment-{$this->appointment->id}")
            ->renotify()
            ->data(['appointment_id' => $this->appointment->id, 'kind' => $this->kind]);
    }

    public function toTwilio(object $notifiable): array
    {
        return [
            'mode' => $this->twilioMode($notifiable) ?? 'sms',
            'body' => "{$this->title()}: {$this->body()}",
        ];
    }

    private function time($date): string
    {
        return $date->copy()->timezone(config('app.timezone'))->format('H:i');
    }

    private function day($date): string
    {
        return $date->copy()->timezone(config('app.timezone'))->format('d/m');
    }
}
