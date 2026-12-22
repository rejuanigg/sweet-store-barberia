<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Shop;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AppointmentTest extends TestCase
{
    use RefreshDatabase;

    private Shop $shop;
    private User $owner;
    private User $barber;
    private User $client;

    protected function setUp(): void
    {
        parent::setUp();

        // Martes 22/12/2026 09:00. Los turnos se piden para el miércoles (weekday 3).
        Carbon::setTestNow(Carbon::parse('2026-12-22 09:00:00', 'America/Argentina/Buenos_Aires'));

        $this->shop = Shop::factory()->create();
        $this->owner = User::factory()->create(['role' => 'owner', 'business_id' => $this->shop->business_id]);
        $this->barber = $this->makeBarber('Bruno');
        $this->client = User::factory()->create(['role' => 'client']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeBarber(string $name): User
    {
        $barber = User::factory()->create(['name' => $name, 'role' => 'employed', 'shop_id' => $this->shop->id]);
        $barber->schedules()->create(['weekday' => 3, 'start_time' => '10:00', 'end_time' => '18:00']);

        return $barber;
    }

    private function book(User $client, User $barber, string $at): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($client);

        return $this->postJson('/api/appointments', ['barber_id' => $barber->id, 'starts_at' => $at]);
    }

    public function test_lists_only_barbers_free_at_that_time(): void
    {
        $busy = $this->makeBarber('Ocupado');
        $paused = $this->makeBarber('Pausado');
        $paused->forceFill(['is_available' => false])->save();
        $this->book($this->client, $busy, '2026-12-23 11:00')->assertCreated();

        $ids = collect($this->getJson("/api/shops/{$this->shop->id}/barbers/available?at=".urlencode('2026-12-23 11:00'))
            ->assertOk()->json('data'))->pluck('id');

        $this->assertEquals([$this->barber->id], $ids->all());

        // Fuera del horario de trabajo no hay nadie.
        $this->getJson("/api/shops/{$this->shop->id}/barbers/available?at=".urlencode('2026-12-23 20:00'))
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_client_can_book_and_sees_wait_info(): void
    {
        $this->book($this->client, $this->barber, '2026-12-23 11:00')
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.duration_minutes', 30)
            ->assertJsonPath('data.people_ahead', 0);

        $other = User::factory()->create(['role' => 'client']);
        $this->book($other, $this->barber, '2026-12-23 11:30')
            ->assertCreated()
            ->assertJsonPath('data.people_ahead', 1);
    }

    public function test_booking_rules(): void
    {
        $this->book($this->client, $this->barber, '2026-12-23 11:00')->assertCreated();

        $other = User::factory()->create(['role' => 'client']);
        $this->book($other, $this->barber, '2026-12-23 11:20')->assertStatus(422);   // superpuesto
        $this->book($other, $this->barber, '2026-12-23 09:00')->assertStatus(422);   // antes del horario
        $this->book($other, $this->barber, '2026-12-23 17:40')->assertStatus(422);   // termina después del cierre
        $this->book($other, $this->barber, '2026-12-23 12:05')->assertStatus(422);   // no es múltiplo de 10
        $this->book($other, $this->barber, '2026-12-22 08:00')->assertStatus(422);   // pasado
        $this->book($other, $this->barber, '2026-12-24 11:00')->assertStatus(422);   // jueves sin horario

        $this->barber->forceFill(['is_available' => false])->save();
        $this->book($other, $this->barber, '2026-12-23 14:00')->assertStatus(422);   // pausado
    }

    public function test_barber_sets_duration_and_extends_in_steps_of_ten(): void
    {
        $first = $this->book($this->client, $this->barber, '2026-12-23 11:00')->json('data.id');
        $other = User::factory()->create(['role' => 'client']);
        $second = $this->book($other, $this->barber, '2026-12-23 11:30')->json('data.id');

        Sanctum::actingAs($this->barber);

        $this->patchJson("/api/appointments/$first/status", ['status' => 'confirmed', 'duration_minutes' => 40])
            ->assertOk()
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.duration_minutes', 40);

        // El segundo turno (11:30) se corre a las 11:40.
        $this->assertEquals('11:40', Appointment::find($second)->starts_at->format('H:i'));

        $this->patchJson("/api/appointments/$first/duration", ['extend_minutes' => 10])
            ->assertOk()->assertJsonPath('data.duration_minutes', 50);
        $this->assertEquals('11:50', Appointment::find($second)->starts_at->format('H:i'));

        $this->patchJson("/api/appointments/$first/duration", ['extend_minutes' => 15])->assertStatus(422);
        $this->patchJson("/api/appointments/$first/duration", ['duration_minutes' => 45])->assertStatus(422);
        $this->patchJson("/api/appointments/$first/duration", ['duration_minutes' => 30, 'extend_minutes' => 10])->assertStatus(422);

        // Acortar no adelanta al siguiente.
        $this->patchJson("/api/appointments/$first/duration", ['duration_minutes' => 20])->assertOk();
        $this->assertEquals('11:50', Appointment::find($second)->starts_at->format('H:i'));
    }

    public function test_extension_does_not_push_appointments_that_still_fit(): void
    {
        $first = $this->book($this->client, $this->barber, '2026-12-23 11:00')->json('data.id');
        $other = User::factory()->create(['role' => 'client']);
        $second = $this->book($other, $this->barber, '2026-12-23 13:00')->json('data.id');

        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/appointments/$first/duration", ['extend_minutes' => 30])->assertOk();

        $this->assertEquals('13:00', Appointment::find($second)->starts_at->format('H:i'));
    }

    public function test_status_flow_and_invalid_transitions(): void
    {
        $id = $this->book($this->client, $this->barber, '2026-12-23 11:00')->json('data.id');

        Sanctum::actingAs($this->barber);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'completed'])->assertStatus(422);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertOk();
        $this->patchJson("/api/appointments/$id/status", ['status' => 'in_progress'])
            ->assertOk()->assertJsonPath('data.people_ahead', 0);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'completed'])->assertOk();
        $this->patchJson("/api/appointments/$id/status", ['status' => 'cancelled'])->assertStatus(422);

        // Un turno completado libera el horario.
        $other = User::factory()->create(['role' => 'client']);
        $this->book($other, $this->barber, '2026-12-23 11:00')->assertCreated();
    }

    public function test_permissions(): void
    {
        $id = $this->book($this->client, $this->barber, '2026-12-23 11:00')->json('data.id');

        // El cliente no gestiona el turno.
        Sanctum::actingAs($this->client);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertForbidden();
        $this->patchJson("/api/appointments/$id/duration", ['extend_minutes' => 10])->assertForbidden();

        // Otro barbero (mismo comercio) tampoco.
        Sanctum::actingAs($this->makeBarber('Otro'));
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertForbidden();
        $this->getJson("/api/appointments/$id")->assertForbidden();

        // Otro cliente no puede ver ni cancelar.
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson("/api/appointments/$id")->assertForbidden();
        $this->patchJson("/api/appointments/$id/cancel")->assertForbidden();

        // El owner del comercio sí.
        Sanctum::actingAs($this->owner);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertOk();

        // Barberos no reservan turnos.
        Sanctum::actingAs($this->barber);
        $this->postJson('/api/appointments', ['barber_id' => $this->barber->id, 'starts_at' => '2026-12-23 15:00'])
            ->assertForbidden();
    }

    public function test_client_can_cancel_and_list_own_appointments(): void
    {
        $id = $this->book($this->client, $this->barber, '2026-12-23 11:00')->json('data.id');

        $this->getJson('/api/appointments?scope=active')->assertOk()->assertJsonCount(1, 'data');

        $this->patchJson("/api/appointments/$id/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->patchJson("/api/appointments/$id/cancel")->assertStatus(422);

        $this->getJson('/api/appointments?scope=active')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/appointments?scope=history')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_barber_manages_schedule_and_availability(): void
    {
        Sanctum::actingAs($this->barber);

        $this->putJson('/api/barber/schedule', ['schedules' => [
            ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '13:00'],
            ['weekday' => 1, 'start_time' => '15:00', 'end_time' => '20:00'],
        ]])->assertOk()->assertJsonCount(2, 'data.schedules');

        $this->putJson('/api/barber/schedule', ['schedules' => [
            ['weekday' => 1, 'start_time' => '09:00', 'end_time' => '13:00'],
            ['weekday' => 1, 'start_time' => '12:00', 'end_time' => '15:00'],
        ]])->assertStatus(422);

        $this->putJson('/api/barber/schedule', ['schedules' => [
            ['weekday' => 1, 'start_time' => '13:00', 'end_time' => '09:00'],
        ]])->assertStatus(422);

        $this->patchJson('/api/barber/availability', ['is_available' => false])
            ->assertOk()->assertJsonPath('data.is_available', false);
    }
}
