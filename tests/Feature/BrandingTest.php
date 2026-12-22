<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Shop;
use App\Models\User;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

/** Logo, fondo y color de la barbería. */
class BrandingTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private Business $business;
    private User $owner;
    private array $uploaded = [];
    private array $destroyed = [];
    private bool $cloudDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create();
        $this->owner = User::factory()->create(['role' => 'owner', 'business_id' => $this->business->id]);

        // Cloudinary simulado: registra qué se sube y qué se borra.
        $api = Mockery::mock(UploadApi::class);
        $api->shouldReceive('upload')->andReturnUsing(function ($path, $options = []) {
            if ($this->cloudDown) {
                throw new \RuntimeException('cloudinary down');
            }
            $n = count($this->uploaded) + 1;
            $this->uploaded[] = ['folder' => $options['folder'] ?? null];

            return new ApiResponse(['secure_url' => "https://cdn.test/img-$n.png", 'public_id' => "pid-$n"], []);
        });
        $api->shouldReceive('destroy')->andReturnUsing(function ($publicId) {
            $this->destroyed[] = $publicId;

            return new ApiResponse(['result' => 'ok'], []);
        });
        $cloud = Mockery::mock(Cloudinary::class);
        $cloud->shouldReceive('uploadApi')->andReturn($api);
        $this->app->instance(Cloudinary::class, $cloud);
    }

    private function png(string $name = 'logo.png', int $extraBytes = 0): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG).str_repeat('0', $extraBytes));
    }

    public function test_owner_sets_logo_background_and_color_and_everyone_can_read_them(): void
    {
        Sanctum::actingAs($this->owner);

        $this->post("/api/businesses/{$this->business->id}/branding", [
            'logo' => $this->png(),
            'background' => $this->png('fondo.png'),
            'primary_color' => '#1F6FEB',
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.branding.logo_url', 'https://cdn.test/img-1.png')
            ->assertJsonPath('data.branding.background_url', 'https://cdn.test/img-2.png')
            ->assertJsonPath('data.branding.primary_color', '#1f6feb')
            ->assertJsonMissingPath('data.logo_public_id');

        $this->assertEquals('sweet-store/businesses/'.$this->business->id, $this->uploaded[0]['folder']);

        // Público: el cliente ve la marca antes de iniciar sesión.
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/businesses/{$this->business->id}")
            ->assertJsonPath('data.branding.primary_color', '#1f6feb');

        $shop = Shop::factory()->create(['business_id' => $this->business->id]);
        $this->getJson("/api/shops/{$shop->id}")
            ->assertJsonPath('data.business.branding.logo_url', 'https://cdn.test/img-1.png');
    }

    public function test_replacing_an_image_deletes_the_old_remote_asset(): void
    {
        Sanctum::actingAs($this->owner);
        $url = "/api/businesses/{$this->business->id}/branding";

        $this->post($url, ['logo' => $this->png()], ['Accept' => 'application/json'])->assertOk();
        $this->post($url, ['logo' => $this->png()], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.branding.logo_url', 'https://cdn.test/img-2.png');

        $this->assertEquals(['pid-1'], $this->destroyed);
    }

    public function test_changing_only_the_color_keeps_the_images_and_empty_clears_it(): void
    {
        Sanctum::actingAs($this->owner);
        $url = "/api/businesses/{$this->business->id}/branding";

        $this->post($url, ['logo' => $this->png(), 'primary_color' => '#000000'], ['Accept' => 'application/json'])->assertOk();
        $this->post($url, ['primary_color' => '#ABCDEF'], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.branding.logo_url', 'https://cdn.test/img-1.png')
            ->assertJsonPath('data.branding.primary_color', '#abcdef');
        $this->assertCount(1, $this->uploaded);

        $this->post($url, ['primary_color' => ''], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.branding.primary_color', null);
    }

    public function test_remove_logo_and_background(): void
    {
        Sanctum::actingAs($this->owner);
        $url = "/api/businesses/{$this->business->id}/branding";
        $this->post($url, ['logo' => $this->png(), 'background' => $this->png()], ['Accept' => 'application/json'])->assertOk();

        $this->deleteJson("$url/logo")->assertOk()->assertJsonPath('data.branding.logo_url', null)
            ->assertJsonPath('data.branding.background_url', 'https://cdn.test/img-2.png');
        $this->assertEquals(['pid-1'], $this->destroyed);

        $this->deleteJson("$url/background")->assertOk()->assertJsonPath('data.branding.background_url', null);
        $this->deleteJson("$url/other")->assertNotFound();
    }

    public function test_validation(): void
    {
        Sanctum::actingAs($this->owner);
        $url = "/api/businesses/{$this->business->id}/branding";
        $h = ['Accept' => 'application/json'];

        $this->post($url, [], $h)->assertStatus(422);
        $this->post($url, ['primary_color' => 'rojo'], $h)->assertStatus(422);
        $this->post($url, ['primary_color' => '#12345'], $h)->assertStatus(422);
        $this->post($url, ['logo' => UploadedFile::fake()->createWithContent('x.svg', '<svg onload="alert(1)"/>')], $h)->assertStatus(422);
        $this->post($url, ['logo' => UploadedFile::fake()->createWithContent('x.pdf', '%PDF-1.4')], $h)->assertStatus(422);
        $this->post($url, ['logo' => $this->png('big.png', 3 * 1024 * 1024)], $h)->assertStatus(422);   // límite del logo: 2 MB

        $this->assertCount(0, $this->uploaded);
    }

    public function test_only_the_owner_of_that_business_can_change_it(): void
    {
        $h = ['Accept' => 'application/json'];
        $url = "/api/businesses/{$this->business->id}/branding";
        $shop = Shop::factory()->create(['business_id' => $this->business->id]);

        foreach (['manager', 'employed', 'client'] as $role) {
            Sanctum::actingAs(User::factory()->create(['role' => $role, 'shop_id' => $role === 'client' ? null : $shop->id]));
            $this->post($url, ['primary_color' => '#112233'], $h)->assertForbidden();
            $this->deleteJson("$url/logo")->assertForbidden();
        }

        $foreignOwner = User::factory()->create(['role' => 'owner', 'business_id' => Business::factory()->create()->id]);
        Sanctum::actingAs($foreignOwner);
        $this->post($url, ['primary_color' => '#112233'], $h)->assertForbidden();
        $this->deleteJson("$url/logo")->assertForbidden();

        $this->assertNull($this->business->fresh()->primary_color);
    }

    public function test_storage_outage_returns_502_and_changes_nothing(): void
    {
        Sanctum::actingAs($this->owner);
        $this->cloudDown = true;

        $this->post("/api/businesses/{$this->business->id}/branding", [
            'logo' => $this->png(), 'primary_color' => '#112233',
        ], ['Accept' => 'application/json'])->assertStatus(502);

        $fresh = $this->business->fresh();
        $this->assertNull($fresh->logo_url);
        $this->assertNull($fresh->primary_color);
    }

    public function test_me_carries_the_brand_for_staff_and_not_for_clients(): void
    {
        $this->business->forceFill(['logo_url' => 'https://cdn.test/l.png', 'primary_color' => '#112233'])->save();
        $shop = Shop::factory()->create(['business_id' => $this->business->id]);

        $staff = [
            $this->owner,
            User::factory()->create(['role' => 'manager', 'shop_id' => $shop->id]),
            User::factory()->create(['role' => 'employed', 'shop_id' => $shop->id]),
        ];
        foreach ($staff as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/me')->assertOk()
                ->assertJsonPath('data.brand.id', $this->business->id)
                ->assertJsonPath('data.brand.logo_url', 'https://cdn.test/l.png')
                ->assertJsonPath('data.brand.primary_color', '#112233');
        }

        Sanctum::actingAs(User::factory()->create(['role' => 'client']));
        $this->getJson('/api/me')->assertOk()->assertJsonMissingPath('data.brand');
    }
}
