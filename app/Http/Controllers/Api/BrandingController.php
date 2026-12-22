<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BusinessResource;
use App\Models\Business;
use App\Services\BrandingService;
use Illuminate\Http\Request;

/** Personalización de la barbería: logo, fondo y color principal. Solo el owner. */
class BrandingController extends Controller
{
    public function __construct(private BrandingService $service)
    {
    }

    /**
     * POST /businesses/{business}/branding (multipart/form-data)
     * Cualquier combinación de: logo, background, primary_color (#RRGGBB; vacío lo borra).
     */
    public function update(Request $request, Business $business)
    {
        $this->authorizeOwner($request, $business);

        $data = $request->validate([
            'logo' => 'sometimes|file|image|mimes:png,jpg,jpeg,webp|max:2048',
            'background' => 'sometimes|file|image|mimes:png,jpg,jpeg,webp|max:5120',
            'primary_color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], [
            'primary_color.regex' => 'El color debe tener el formato #RRGGBB, por ejemplo #1f6feb.',
        ]);

        abort_if(
            ! $request->hasFile('logo') && ! $request->hasFile('background') && ! $request->has('primary_color'),
            422,
            'Envía al menos un logo, un fondo o un color.'
        );

        $this->service->update($business, [
            'logo' => $request->file('logo'),
            'background' => $request->file('background'),
        ], $request->has('primary_color') ? ['primary_color' => $data['primary_color'] ?? null] : []);

        return new BusinessResource($business->refresh());
    }

    /** DELETE /businesses/{business}/branding/{asset}  (logo o background) */
    public function destroy(Request $request, Business $business, string $asset)
    {
        $this->authorizeOwner($request, $business);
        abort_unless(in_array($asset, BrandingService::ASSETS, true), 404);

        return new BusinessResource($this->service->remove($business, $asset));
    }

    private function authorizeOwner(Request $request, Business $business): void
    {
        abort_unless($request->user()->business_id === $business->id, 403, 'No Autorizado');
    }
}
