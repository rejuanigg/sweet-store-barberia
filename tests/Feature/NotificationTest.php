<?php

namespace Tests\Feature;

use App\Events\AppointmentQueueChanged;
use App\Models\Appointment;
use App\Models\Shop;
use App\Models\User;
use App\Notifications\AppointmentNotice;
use App\Notifications\Channels\TwilioChannel;
use Carbon\Carbon;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use NotificationChannels\WebPush\WebPushChannel;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;
    private User $barber;
    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        // Martes 22/12/2026 09:00; los turnos se piden para el miércoles (weekday 3).
        Carbon::setTestNow(Carbon::parse('2026-12-22 09:00:00', 'America/Argentina/Buenos_Aires'));

        $this->shop = Shop::factory()->create();
        $this->owner = User::factory()->create(['role' => 'owner', 'business_id' => $this->shop->business_id]);
        $this->barber = User::factory()->create(['name' => 'Bruno', 'role' => 'employed', 'shop_id' => $this->shop->id]);
        $this->barber->schedules()->create(['weekday' => 3, 'start_time' => '10:00', 'end_time' => '18:00']);
        $this->client = User::factory()->create(['role' => 'client']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function book(User $client, string $at): int
    {
        Sanctum::actingAs($client);

        return $this->postJson('/api/appointments', ['barber_id' => $this->barber->id, 'starts_at' => $at])
            ->assertCreated()->json('data.id');
    }

    private function kinds(User $user): array
    {
        return Notification::sent($user, AppointmentNotice::class)->pluck('kind')->all();
    }

    // ---------- Fase 1: base de datos + email ----------

    public function test_notifies_barber_of_new_request_and_client_of_each_step(): void
    {
        Notification::fake();
        Event::fake([AppointmentQueueChanged::class]);

        $id = $this->book($this->client, '2026-12-23 11:00');
        $this->assertEquals(['requested'], $this->kinds($this->barber));

        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed', 'duration_minutes' => 40])->assertOk();
        $this->patchJson("/api/appointments/$id/status", ['status' => 'in_progress'])->assertOk();

        $this->assertEquals(['confirmed', 'started'], $this->kinds($this->client));

        Notification::assertSentTo($this->client, AppointmentNotice::class, function ($n, $channels) {
            // Preferencias por defecto: base de datos, tiempo real y email; sin push ni teléfono.
            return $n->kind === 'confirmed'
                && $channels === ['database', 'broadcast', 'mail']
                && str_contains($n->body(), '40 min');
        });
    }

    public function test_cancellations_notify_the_other_side(): void
    {
        Notification::fake();
        Event::fake([AppointmentQueueChanged::class]);

        $byClient = $this->book($this->client, '2026-12-23 11:00');
        $other = User::factory()->create(['role' => 'client']);
        $byShop = $this->book($other, '2026-12-23 14:00');

        Sanctum::actingAs($this->client);
        $this->patchJson("/api/appointments/$byClient/cancel")->assertOk();

        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/appointments/$byShop/status", ['status' => 'cancelled'])->assertOk();

        $this->assertEquals(['requested', 'requested', 'cancelled_by_client'], $this->kinds($this->barber));
        $this->assertEquals(['cancelled_by_shop'], $this->kinds($other));
        $this->assertEquals([], $this->kinds($this->client));
    }

    public function test_duration_cannot_be_set_on_a_non_confirm_transition(): void
    {
        $id = $this->book($this->client, '2026-12-23 11:00');

        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'cancelled', 'duration_minutes' => 40])
            ->assertStatus(422);
    }

    public function test_extending_notifies_the_client_and_those_who_got_pushed_back(): void
    {
        Notification::fake();
        Event::fake([AppointmentQueueChanged::class]);

        $first = $this->book($this->client, '2026-12-23 11:00');
        $other = User::factory()->create(['role' => 'client']);
        $this->book($other, '2026-12-23 11:30');

        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/appointments/$first/duration", ['extend_minutes' => 20])->assertOk();

        $this->assertEquals(['duration_changed'], $this->kinds($this->client));
        $this->assertEquals(['rescheduled'], $this->kinds($other));

        Notification::assertSentTo($other, AppointmentNotice::class, fn ($n) => $n->kind === 'rescheduled'
            && str_contains($n->body(), 'de las 11:30 a las 11:50'));
    }

    public function test_notification_inbox_flow_with_real_database_channel(): void
    {
        $id = $this->book($this->client, '2026-12-23 11:00');

        // El barbero recibió la solicitud (cola sync + canal database real).
        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertOk();

        $list = $this->getJson('/api/notifications')->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.kind', 'requested')
            ->assertJsonPath('data.0.appointment_id', $id)
            ->json();

        $notificationId = $list['data'][0]['id'];

        // Otro usuario no puede leerla.
        Sanctum::actingAs($this->client);
        $this->getJson('/api/notifications')->assertOk()->assertJsonPath('data.0.kind', 'confirmed');
        $this->patchJson("/api/notifications/$notificationId/read")->assertNotFound();

        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/notifications/$notificationId/read")->assertOk();
        $this->getJson('/api/notifications?unread=1')->assertOk()->assertJsonPath('unread_count', 0)->assertJsonCount(0, 'data');

        Sanctum::actingAs($this->client);
        $this->postJson('/api/notifications/read-all')->assertOk();
        $this->getJson('/api/notifications')->assertJsonPath('unread_count', 0);

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/notifications')->assertUnauthorized();
    }

    public function test_reminder_command_sends_once_and_only_for_confirmed_soon(): void
    {
        Notification::fake();
        Event::fake([AppointmentQueueChanged::class]);

        $soon = $this->book($this->client, '2026-12-23 11:00');
        $pending = $this->book(User::factory()->create(['role' => 'client']), '2026-12-23 12:00');

        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/appointments/$soon/status", ['status' => 'confirmed'])->assertOk();

        // 24 h antes: todavía no.
        $this->artisan('appointments:send-reminders')->assertSuccessful();
        $this->assertEquals(['confirmed'], $this->kinds($this->client));

        // 10 minutos antes: sí, una sola vez. El pendiente nunca recibe recordatorio.
        Carbon::setTestNow(Carbon::parse('2026-12-23 10:50', 'America/Argentina/Buenos_Aires'));
        $this->artisan('appointments:send-reminders')->assertSuccessful();
        $this->artisan('appointments:send-reminders')->assertSuccessful();

        $this->assertEquals(['confirmed', 'reminder'], $this->kinds($this->client));
        $this->assertNotNull(Appointment::find($soon)->reminder_sent_at);
        $this->assertNull(Appointment::find($pending)->reminder_sent_at);
    }

    public function test_pushed_back_appointment_gets_a_new_reminder(): void
    {
        Notification::fake();
        Event::fake([AppointmentQueueChanged::class]);

        $first = $this->book($this->client, '2026-12-23 11:00');
        $other = User::factory()->create(['role' => 'client']);
        $second = $this->book($other, '2026-12-23 11:30');

        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/appointments/$second/status", ['status' => 'confirmed'])->assertOk();
        Appointment::whereKey($second)->update(['reminder_sent_at' => now()]);

        $this->patchJson("/api/appointments/$first/duration", ['extend_minutes' => 30])->assertOk();

        $this->assertNull(Appointment::find($second)->reminder_sent_at);
    }

    // ---------- Fase 2: tiempo real + Web Push ----------

    public function test_queue_change_event_is_dispatched_and_targets_only_involved_users(): void
    {
        Event::fake([AppointmentQueueChanged::class]);

        $id = $this->book($this->client, '2026-12-23 11:00');
        $outsider = User::factory()->create(['role' => 'client']);

        Event::assertDispatched(AppointmentQueueChanged::class, 1);

        $event = new AppointmentQueueChanged(Appointment::find($id));
        $channels = collect($event->broadcastOn())->map(fn (PrivateChannel $c) => $c->name)->all();

        $this->assertEqualsCanonicalizing([
            "private-App.Models.User.{$this->client->id}",
            "private-App.Models.User.{$this->barber->id}",
            "private-App.Models.User.{$this->owner->id}",
        ], $channels);
        $this->assertNotContains("private-App.Models.User.{$outsider->id}", $channels);
        $this->assertEquals(['barber_id' => $this->barber->id], $event->broadcastWith());
    }

    public function test_private_channel_auth_works_with_sanctum_and_is_per_user(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'key',
            'broadcasting.connections.reverb.secret' => 'secret',
            'broadcasting.connections.reverb.app_id' => 'app',
        ]);
        // Los canales se registraron en el driver "null" de PHPUnit; se vuelven a registrar en reverb.
        require base_path('routes/channels.php');
        $socket = ['socket_id' => '1234.5678'];

        $this->postJson('/api/broadcasting/auth', $socket + ['channel_name' => "private-App.Models.User.{$this->client->id}"])
            ->assertUnauthorized();

        Sanctum::actingAs($this->client);
        $this->postJson('/api/broadcasting/auth', $socket + ['channel_name' => "private-App.Models.User.{$this->client->id}"])
            ->assertOk()->assertJsonStructure(['auth']);

        // No puede escuchar el canal de otro usuario.
        $this->postJson('/api/broadcasting/auth', $socket + ['channel_name' => "private-App.Models.User.{$this->barber->id}"])
            ->assertForbidden();
    }

    public function test_web_push_subscription_enables_the_push_channel(): void
    {
        config(['webpush.vapid.public_key' => 'public-key-123']);
        $appointment = Appointment::factory()->make();   // solo para armar el aviso
        Sanctum::actingAs($this->client);

        $this->getJson('/api/push/public-key')->assertOk()->assertJsonPath('public_key', 'public-key-123');

        $payload = ['endpoint' => 'https://push.example.com/abc', 'keys' => ['p256dh' => 'k', 'auth' => 'a']];
        $this->postJson('/api/push-subscriptions', [...$payload, 'keys' => ['p256dh' => 'k']])->assertStatus(422);
        $this->postJson('/api/push-subscriptions', $payload)->assertCreated();
        $this->postJson('/api/push-subscriptions', $payload)->assertCreated();   // idempotente
        $this->assertEquals(1, $this->client->pushSubscriptions()->count());

        $notice = new AppointmentNotice($appointment, 'confirmed');
        $this->assertContains(WebPushChannel::class, $notice->via($this->client));

        $this->client->forceFill(['notification_preferences' => ['push' => false]])->save();
        $this->assertNotContains(WebPushChannel::class, $notice->via($this->client->fresh()));

        $this->deleteJson('/api/push-subscriptions', ['endpoint' => $payload['endpoint']])->assertNoContent();
        $this->assertEquals(0, $this->client->pushSubscriptions()->count());
    }

    // ---------- Fase 3: WhatsApp / SMS ----------

    public function test_preferences_validation(): void
    {
        Sanctum::actingAs($this->client);

        $this->getJson('/api/notification-preferences')->assertOk()
            ->assertJsonPath('data.email', true)
            ->assertJsonPath('data.whatsapp', false)
            ->assertJsonPath('data.available.whatsapp', false);

        $this->patchJson('/api/notification-preferences', ['whatsapp' => true])->assertStatus(422);
        $this->patchJson('/api/notification-preferences', ['phone' => '11 2233-4455'])->assertStatus(422);

        $this->patchJson('/api/notification-preferences', ['phone' => '+5491122334455', 'whatsapp' => true, 'email' => false])
            ->assertOk()
            ->assertJsonPath('data.whatsapp', true)
            ->assertJsonPath('data.email', false)
            ->assertJsonPath('data.phone', '+5491122334455');

        // No se puede borrar el teléfono con WhatsApp activo.
        $this->patchJson('/api/notification-preferences', ['phone' => null])->assertStatus(422);
    }

    public function test_whatsapp_is_sent_only_when_configured_opted_in_and_critical(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1'], 201)]);
        Event::fake([AppointmentQueueChanged::class]);

        $this->client->forceFill([
            'phone' => '+5491122334455',
            'notification_preferences' => ['whatsapp' => true],
        ])->save();

        $id = $this->book($this->client, '2026-12-23 11:00');
        Sanctum::actingAs($this->barber);

        // Sin credenciales de Twilio no se envía nada.
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertOk();
        Http::assertNothingSent();

        config(['services.twilio' => ['sid' => 'AC1', 'token' => 'tok', 'whatsapp_from' => '+14155238886', 'sms_from' => '+15005550006']]);

        // 'duration_changed' no es crítico: no gasta un mensaje de pago.
        $this->patchJson("/api/appointments/$id/duration", ['extend_minutes' => 10])->assertOk();
        Http::assertNothingSent();

        // 'started' sí.
        $this->patchJson("/api/appointments/$id/status", ['status' => 'in_progress'])->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/Accounts/AC1/Messages.json')
            && $r['To'] === 'whatsapp:+5491122334455'
            && $r['From'] === 'whatsapp:+14155238886'
            && str_contains($r['Body'], 'Bruno'));
    }

    public function test_sms_fallback_and_twilio_failures_do_not_break_the_flow(): void
    {
        Http::fake(['api.twilio.com/*' => Http::response(['message' => 'boom'], 500)]);
        Event::fake([AppointmentQueueChanged::class]);
        config(['services.twilio' => ['sid' => 'AC1', 'token' => 'tok', 'whatsapp_from' => null, 'sms_from' => '+15005550006']]);

        $this->client->forceFill([
            'phone' => '+5491122334455',
            'notification_preferences' => ['sms' => true, 'whatsapp' => true],
        ])->save();

        $id = $this->book($this->client, '2026-12-23 11:00');
        Sanctum::actingAs($this->barber);

        // Twilio responde 500: el turno igual se confirma y el aviso queda en la base de datos.
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertOk();

        Http::assertSent(fn ($r) => $r['To'] === '+5491122334455' && $r['From'] === '+15005550006');
        $this->assertEquals(1, $this->client->notifications()->where('data->kind', 'confirmed')->count());
        $this->assertTrue(TwilioChannel::isConfigured('sms'));
        $this->assertFalse(TwilioChannel::isConfigured('whatsapp'));
    }
}
