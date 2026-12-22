<?php

namespace Tests\Feature;

use App\Events\AppointmentQueueChanged;
use App\Models\Appointment;
use App\Models\Business;
use App\Models\Shop;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Aislamiento entre sucursales y el rol de gerente. */
class ManagerTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Shop $a;
    private Shop $b;
    private User $owner;
    private User $managerA;
    private User $managerB;
    private User $barberA;
    private User $barberB;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-22 09:00:00', 'America/Argentina/Buenos_Aires'));

        $this->business = Business::factory()->create();
        $this->a = Shop::factory()->create(['business_id' => $this->business->id, 'name' => 'A']);
        $this->b = Shop::factory()->create(['business_id' => $this->business->id, 'name' => 'B']);
        $this->owner = User::factory()->create(['role' => 'owner', 'business_id' => $this->business->id]);
        $this->managerA = User::factory()->create(['role' => 'manager', 'shop_id' => $this->a->id]);
        $this->managerB = User::factory()->create(['role' => 'manager', 'shop_id' => $this->b->id]);
        $this->barberA = $this->barberAt($this->a, 'Ana');
        $this->barberB = $this->barberAt($this->b, 'Beto');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function barberAt(Shop $shop, string $name): User
    {
        $barber = User::factory()->create(['name' => $name, 'role' => 'employed', 'shop_id' => $shop->id]);
        $barber->schedules()->create(['weekday' => 3, 'start_time' => '10:00', 'end_time' => '18:00']);

        return $barber;
    }

    private function book(User $barber, string $at = '2026-12-23 11:00'): int
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'client']));

        return $this->postJson('/api/appointments', ['barber_id' => $barber->id, 'starts_at' => $at])
            ->assertCreated()->json('data.id');
    }

    private function ids(string $url): array
    {
        return collect($this->getJson($url)->assertOk()->json('data'))->pluck('id')->all();
    }

    // ---------- Aislamiento: un turno de la sucursal A no existe para la B ----------

    public function test_an_appointment_for_branch_a_never_shows_up_in_branch_b(): void
    {
        $inA = $this->book($this->barberA);
        $inB = $this->book($this->barberB);

        $this->assertEquals($this->a->id, Appointment::find($inA)->shop_id);
        $this->assertEquals($this->b->id, Appointment::find($inB)->shop_id);

        // Lo que ve cada quien.
        Sanctum::actingAs($this->barberB);
        $this->assertEquals([$inB], $this->ids('/api/appointments'));

        Sanctum::actingAs($this->managerB);
        $this->assertEquals([$inB], $this->ids('/api/appointments'));
        // Aunque pida explícitamente la sucursal ajena, no ve nada.
        $this->assertEquals([], $this->ids("/api/appointments?shop_id={$this->a->id}"));

        Sanctum::actingAs($this->managerA);
        $this->assertEquals([$inA], $this->ids('/api/appointments'));

        Sanctum::actingAs($this->owner);
        $this->assertEqualsCanonicalizing([$inA, $inB], $this->ids('/api/appointments'));
        $this->assertEquals([$inA], $this->ids("/api/appointments?shop_id={$this->a->id}"));
    }

    public function test_staff_of_one_branch_cannot_read_or_change_the_other_branch(): void
    {
        $inA = $this->book($this->barberA);

        foreach ([$this->managerB, $this->barberB] as $intruder) {
            Sanctum::actingAs($intruder);
            $this->getJson("/api/appointments/$inA")->assertForbidden();
            $this->patchJson("/api/appointments/$inA/status", ['status' => 'confirmed'])->assertForbidden();
            $this->patchJson("/api/appointments/$inA/duration", ['extend_minutes' => 10])->assertForbidden();
        }

        $this->assertEquals('pending', Appointment::find($inA)->status);
    }

    public function test_barbers_are_only_available_in_their_own_branch(): void
    {
        $at = urlencode('2026-12-23 11:00');

        $names = fn (Shop $s) => collect($this->getJson("/api/shops/{$s->id}/barbers/available?at=$at")
            ->assertOk()->json('data'))->pluck('name')->all();

        $this->assertEquals(['Ana'], $names($this->a));
        $this->assertEquals(['Beto'], $names($this->b));
    }

    // ---------- Gerente ----------

    public function test_manager_runs_the_whole_queue_of_his_branch(): void
    {
        $second = $this->barberAt($this->a, 'Carla');
        $one = $this->book($this->barberA);
        $two = $this->book($second, '2026-12-23 12:00');

        Sanctum::actingAs($this->managerA);
        $this->assertEqualsCanonicalizing([$one, $two], $this->ids('/api/appointments'));

        $this->patchJson("/api/appointments/$one/status", ['status' => 'confirmed', 'duration_minutes' => 40])->assertOk();
        $this->patchJson("/api/appointments/$two/duration", ['extend_minutes' => 20])->assertOk();
        $this->patchJson("/api/appointments/$two/status", ['status' => 'cancelled'])->assertOk();
    }

    public function test_manager_edits_his_branch_and_its_barbers_only(): void
    {
        $candidate = User::factory()->create(['role' => 'client']);
        Sanctum::actingAs($this->managerA);

        $this->patchJson("/api/shops/{$this->a->id}", ['phone' => '3815551234'])->assertOk();
        $this->postJson("/api/shops/{$this->a->id}/barbers", ['email' => $candidate->email])->assertOk();
        $this->assertEquals($this->a->id, $candidate->fresh()->shop_id);
        $this->deleteJson("/api/shops/{$this->a->id}/barbers/{$candidate->id}")->assertNoContent();

        // La otra sucursal, no.
        $this->patchJson("/api/shops/{$this->b->id}", ['phone' => '1'])->assertForbidden();
        $this->postJson("/api/shops/{$this->b->id}/barbers", ['email' => $candidate->email])->assertForbidden();
        $this->deleteJson("/api/shops/{$this->b->id}/barbers/{$this->barberB->id}")->assertForbidden();
        $this->getJson("/api/shops/{$this->b->id}/staff")->assertForbidden();
    }

    public function test_manager_cannot_do_owner_things(): void
    {
        $candidate = User::factory()->create(['role' => 'client']);
        Sanctum::actingAs($this->managerA);

        $this->postJson('/api/shops', ['name' => 'Nueva'])->assertForbidden();
        $this->deleteJson("/api/shops/{$this->a->id}")->assertForbidden();
        $this->postJson("/api/shops/{$this->a->id}/manager", ['email' => $candidate->email])->assertForbidden();
        $this->deleteJson("/api/shops/{$this->a->id}/manager")->assertForbidden();
        $this->postJson("/api/businesses/{$this->business->id}/branding", ['primary_color' => '#112233'])->assertForbidden();
        $this->patchJson("/api/users/{$this->barberA->id}/role", ['role' => 'client'])->assertForbidden();

        // Ni sumar a un gerente u owner como barbero.
        $this->postJson("/api/shops/{$this->a->id}/barbers", ['email' => $this->managerB->email])->assertStatus(422);
        $this->postJson("/api/shops/{$this->a->id}/barbers", ['email' => $this->owner->email])->assertStatus(422);
    }

    public function test_owner_assigns_replaces_and_removes_the_manager(): void
    {
        $newManager = User::factory()->create(['role' => 'client']);
        $shop = Shop::factory()->create(['business_id' => $this->business->id]);
        Sanctum::actingAs($this->owner);

        $this->postJson("/api/shops/{$shop->id}/manager", ['email' => $newManager->email])
            ->assertOk()->assertJsonPath('data.role', 'manager')->assertJsonPath('data.shop_id', $shop->id);

        // Una sucursal, un gerente.
        $other = User::factory()->create(['role' => 'client']);
        $this->postJson("/api/shops/{$shop->id}/manager", ['email' => $other->email])->assertStatus(422);
        $this->postJson("/api/shops/{$shop->id}/manager", ['email' => $newManager->email])->assertOk();   // idempotente

        $this->getJson("/api/shops/{$shop->id}/staff")->assertOk()
            ->assertJsonPath('data.0.role', 'manager')->assertJsonCount(1, 'data');

        $this->deleteJson("/api/shops/{$shop->id}/manager")->assertNoContent();
        $this->assertEquals('client', $newManager->fresh()->role);
        $this->assertNull($newManager->fresh()->shop_id);
        $this->deleteJson("/api/shops/{$shop->id}/manager")->assertNotFound();

        // Ahora sí se puede designar a otro.
        $this->postJson("/api/shops/{$shop->id}/manager", ['email' => $other->email])->assertOk();
    }

    public function test_manager_assignment_rules(): void
    {
        $foreignBarber = $this->barberAt(Shop::factory()->create(), 'Ajeno');
        Sanctum::actingAs($this->owner);

        $this->postJson("/api/shops/{$this->a->id}/manager", ['email' => $this->owner->email])->assertStatus(422);

        // Un barbero de otra barbería no se puede robar.
        $this->deleteJson("/api/shops/{$this->a->id}/manager")->assertNoContent();
        $this->postJson("/api/shops/{$this->a->id}/manager", ['email' => $foreignBarber->email])->assertStatus(422);

        // Un barbero de la misma barbería con turnos activos tampoco se puede mover.
        $this->book($this->barberB);
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/shops/{$this->a->id}/manager", ['email' => $this->barberB->email])->assertStatus(422);

        // Otro owner no designa gerentes en esta barbería.
        $otherOwner = User::factory()->create(['role' => 'owner', 'business_id' => Business::factory()->create()->id]);
        Sanctum::actingAs($otherOwner);
        $this->postJson("/api/shops/{$this->a->id}/manager", ['email' => $this->managerB->email])->assertForbidden();
    }

    public function test_staff_listing_is_for_owner_and_manager_of_that_branch_only(): void
    {
        Sanctum::actingAs($this->managerA);
        $roles = collect($this->getJson("/api/shops/{$this->a->id}/staff")->assertOk()->json('data'))->pluck('role')->all();
        $this->assertEquals(['manager', 'employed'], $roles);

        Sanctum::actingAs($this->barberA);
        $this->getJson("/api/shops/{$this->a->id}/staff")->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson("/api/shops/{$this->a->id}/staff")->assertForbidden();
    }

    public function test_role_endpoint_is_scoped_to_the_owners_business(): void
    {
        $foreign = $this->barberAt(Shop::factory()->create(), 'Ajeno');
        Sanctum::actingAs($this->owner);

        // Antes un owner podía cambiar el rol de cualquiera, de cualquier barbería.
        $this->patchJson("/api/users/{$foreign->id}/role", ['role' => 'client'])->assertForbidden();
        $this->patchJson("/api/users/{$this->barberA->id}/role", ['role' => 'owner'])->assertStatus(422);
        $this->patchJson("/api/users/{$this->managerA->id}/role", ['role' => 'client'])->assertStatus(422);

        $this->patchJson("/api/users/{$this->barberA->id}/role", ['role' => 'client'])->assertOk();
        $this->assertNull($this->barberA->fresh()->shop_id);
    }

    public function test_live_refresh_reaches_the_manager_of_that_branch_only(): void
    {
        Event::fake([AppointmentQueueChanged::class]);
        $id = $this->book($this->barberA);

        $channels = collect((new AppointmentQueueChanged(Appointment::find($id)))->broadcastOn())
            ->map(fn (PrivateChannel $c) => $c->name)->all();

        $this->assertContains("private-App.Models.User.{$this->managerA->id}", $channels);
        $this->assertContains("private-App.Models.User.{$this->owner->id}", $channels);
        $this->assertNotContains("private-App.Models.User.{$this->managerB->id}", $channels);
        $this->assertNotContains("private-App.Models.User.{$this->barberB->id}", $channels);
    }
}
