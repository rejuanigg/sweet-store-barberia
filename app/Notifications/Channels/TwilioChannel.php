<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * WhatsApp / SMS vía la API REST de Twilio (sin SDK).
 * La notificación define toTwilio(): ['mode' => 'whatsapp'|'sms', 'body' => '...'].
 * Un fallo de este canal nunca debe impedir los demás, por eso solo se registra.
 */
class TwilioChannel
{
    public static function isConfigured(string $mode): bool
    {
        $c = config('services.twilio');

        return $c['sid'] && $c['token'] && $c[$mode.'_from'];
    }

    public function send(object $notifiable, Notification $notification): void
    {
        ['mode' => $mode, 'body' => $body] = $notification->toTwilio($notifiable);

        if (! $notifiable->phone || ! self::isConfigured($mode)) {
            return;
        }

        $prefix = $mode === 'whatsapp' ? 'whatsapp:' : '';
        $config = config('services.twilio');

        try {
            Http::asForm()
                ->withBasicAuth($config['sid'], $config['token'])
                ->timeout(10)
                ->post("https://api.twilio.com/2010-04-01/Accounts/{$config['sid']}/Messages.json", [
                    'From' => $prefix.$config[$mode.'_from'],
                    'To' => $prefix.$notifiable->phone,
                    'Body' => $body,
                ])
                ->throw();
        } catch (Throwable $e) {
            Log::warning("Twilio {$mode} falló para el usuario {$notifiable->id}: {$e->getMessage()}");
        }
    }
}
