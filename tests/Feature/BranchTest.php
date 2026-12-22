<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Business;
use App\Models\Shop;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Una barbería con varias sucursales. */
class BranchTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private Shop $centro;
    private Shop $norte;
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-22 09:00:00', 'America/Argentina/Buenos_Aires'));

        $this->business = Business::factory()->create(['name' => 'Barbería Real']);
        $this->centro = Shop::factory()->create(['business_id' => $this->business->id, 'name' => 'Centro']);
        $this->norte = Shop::factory()->create(['business_id' => $this->business->id, 'name' => 'Norte']);
        $this->owner = User::factory()->create(['role' => 'owner', 'business_id' => $this->business->id]);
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

    private function book(User $client, User $barber, string $at = '2026-12-23 11:00'): int
    {
        Sanctum::actingAs($client);

        return $this->postJson('/api/appointments', ['barber_id' => $barber->id, 'starts_at' => $at])
            ->assertCreated()->json('data.id');
    }

    public function test_owner_creates_business_then_branches(): void
    {
        $newOwner = User::factory()->create(['role' => 'owner']);
        Sanctum::actingAs($newOwner);

        // Sin barbería todavía no puede abrir sucursales.
        $this->postJson('/api/shops', ['name' => 'Centro'])->assertStatus(422);

        $this->postJson('/api/businesses', ['name' => 'Corte Fino'])
            ->assertCreated()->assertJsonPath('data.slug', 'corte-fino');
        $this->postJson('/api/businesses', ['name' => 'Otra'])->assertStatus(422);

        $first = $this->postJson('/api/shops', ['name' => 'Sucursal Centro', 'address' => 'Calle 1 123'])
            ->assertCreated()
            ->assertJsonPath('data.business.name', 'Corte Fino')
            ->json('data.id');
        $this->postJson('/api/shops', ['name' => 'Sucursal Norte'])->assertCreated();

        $this->assertEquals(2, Shop::where('business_id', $newOwner->fresh()->business_id)->count());

        $this->patchJson("/api/shops/$first", ['phone' => '3815550000'])
            ->assertOk()->assertJsonPath('data.phone', '3815550000')->assertJsonPath('data.name', 'Sucursal Centro');
    }

    public function test_public_listing_by_business(): void
    {
        $other = Shop::factory()->create();   // otra barbería

        $this->getJson('/api/businesses')->assertOk()->assertJsonCount(2, 'data');

        $this->getJson("/api/businesses/{$this->business->id}")
            ->assertOk()->assertJsonCount(2, 'data.shops');

        $this->getJson("/api/shops?business_id={$this->business->id}")
            ->assertOk()->assertJsonCount(2, 'data');
        $this->assertNotContains($other->id, collect($this->getJson("/api/shops?business_id={$this->business->id}")->json('data'))->pluck('id'));
    }

    public function test_owner_assigns_and_moves_barbers_between_branches(): void
    {
        $candidate = User::factory()->create(['role' => 'client']);
        Sanctum::actingAs($this->owner);

        $this->postJson("/api/shops/{$this->centro->id}/barbers", ['email' => $candidate->email])->assertOk();
        $candidate->refresh();
        $this->assertEquals('employed', $candidate->role);
        $this->assertEquals($this->centro->id, $candidate->shop_id);

        // Traslado a otra sucursal de la misma barbería.
        $this->postJson("/api/shops/{$this->norte->id}/barbers", ['email' => $candidate->email])->assertOk();
        $this->assertEquals($this->norte->id, $candidate->fresh()->shop_id);

        // Con turnos activos no se puede trasladar.
        $candidate->schedules()->create(['weekday' => 3, 'start_time' => '10:00', 'end_time' => '18:00']);
        $this->book(User::factory()->create(['role' => 'client']), $candidate);
        Sanctum::actingAs($this->owner);
        $this->postJson("/api/shops/{$this->centro->id}/barbers", ['email' => $candidate->email])->assertStatus(422);
        $this->deleteJson("/api/shops/{$this->norte->id}/barbers/{$candidate->id}")->assertStatus(422);
    }

    public function test_owner_cannot_touch_another_business(): void
    {
        $foreignShop = Shop::factory()->create();
        $foreignBarber = $this->barberAt($foreignShop, 'Ajeno');
        $candidate = User::factory()->create(['role' => 'client']);
        Sanctum::actingAs($this->owner);

        $this->patchJson("/api/shops/{$foreignShop->id}", ['name' => 'X'])->assertForbidden();
        $this->deleteJson("/api/shops/{$foreignShop->id}")->assertForbidden();
        $this->postJson("/api/shops/{$foreignShop->id}/barbers", ['email' => $candidate->email])->assertForbidden();
        $this->deleteJson("/api/shops/{$foreignShop->id}/barbers/{$foreignBarber->id}")->assertForbidden();
        $this->patchJson("/api/businesses/{$foreignShop->business_id}", ['name' => 'X'])->assertForbidden();

        // Ni robar un barbero de otra barbería.
        $this->postJson("/api/shops/{$this->centro->id}/barbers", ['email' => $foreignBarber->email])->assertStatus(422);
    }

    public function test_owner_sees_and_manages_appointments_of_every_branch_only(): void
    {
        $inCentro = $this->barberAt($this->centro, 'Cami');
        $inNorte = $this->barberAt($this->norte, 'Nico');
        $foreign = $this->barberAt(Shop::factory()->create(), 'Ajeno');

        $a = $this->book(User::factory()->create(['role' => 'client']), $inCentro);
        $b = $this->book(User::factory()->create(['role' => 'client']), $inNorte);
        $c = $this->book(User::factory()->create(['role' => 'client']), $foreign);

        Sanctum::actingAs($this->owner);

        $ids = collect($this->getJson('/api/appointments')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$a, $b], $ids);

        $this->getJson("/api/appointments?shop_id={$this->norte->id}")
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b)
            ->assertJsonPath('data.0.shop.name', 'Norte');

        $this->patchJson("/api/appointments/$a/status", ['status' => 'confirmed'])->assertOk();
        $this->patchJson("/api/appointments/$b/duration", ['extend_minutes' => 10])->assertOk();
        $this->getJson("/api/appointments/$c")->assertForbidden();
        $this->patchJson("/api/appointments/$c/status", ['status' => 'confirmed'])->assertForbidden();
    }

    public function test_barber_only_manages_own_appointments_in_own_branch(): void
    {
        $inCentro = $this->barberAt($this->centro, 'Cami');
        $inNorte = $this->barberAt($this->norte, 'Nico');
        $id = $this->book(User::factory()->create(['role' => 'client']), $inNorte);

        Sanctum::actingAs($inCentro);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertForbidden();

        Sanctum::actingAs($inNorte);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertOk();
    }

    public function test_client_sees_the_branch_in_the_appointment_and_in_the_notice(): void
    {
        $barber = $this->barberAt($this->norte, 'Nico');
        $client = User::factory()->create(['role' => 'client']);
        $id = $this->book($client, $barber);

        Sanctum::actingAs($client);
        $this->getJson("/api/appointments/$id")
            ->assertOk()
            ->assertJsonPath('data.shop.name', 'Norte')
            ->assertJsonPath('data.shop.address', $this->norte->address);

        Sanctum::actingAs($barber);
        $this->patchJson("/api/appointments/$id/status", ['status' => 'confirmed'])->assertOk();

        Sanctum::actingAs($client);
        $this->assertStringContainsString('en Norte', $this->getJson('/api/notifications')->json('data.0.body'));
    }

    public function test_availability_is_per_branch(): void
    {
        $this->barberAt($this->centro, 'Cami');
        $this->barberAt($this->norte, 'Nico');

        $names = fn (Shop $s) => collect($this->getJson("/api/shops/{$s->id}/barbers/available?at=".urlencode('2026-12-23 11:00'))
            ->assertOk()->json('data'))->pluck('name')->all();

        $this->assertEquals(['Cami'], $names($this->centro));
        $this->assertEquals(['Nico'], $names($this->norte));
    }

    public function test_branch_deletion_rules(): void
    {
        $barber = $this->barberAt($this->centro, 'Cami');
        Sanctum::actingAs($this->owner);

        $this->deleteJson("/api/shops/{$this->centro->id}")->assertStatus(422);   // tiene barberos

        $this->deleteJson("/api/shops/{$this->norte->id}")->assertNoContent();
        $this->assertDatabaseMissing('shops', ['id' => $this->norte->id]);

        // Sin barberos pero con historial tampoco se borra.
        $barber->forceFill(['shop_id' => null])->save();
        Appointment::factory()->create([
            'shop_id' => $this->centro->id,
            'barber_id' => $barber->id,
            'status' => 'completed',
        ]);
        $this->deleteJson("/api/shops/{$this->centro->id}")->assertStatus(422);
    }
}
