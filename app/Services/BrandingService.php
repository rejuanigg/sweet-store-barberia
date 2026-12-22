<?php

namespace App\Services;

use App\Models\Business;
use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Logo y fondo de una barbería, guardados en Cloudinary (mismo cliente que las
 * imágenes de productos). Se sube primero y se escribe la base después; si la
 * base falla, se borra lo recién subido. Lo viejo se borra al final, sin fallar.
 */
class BrandingService
{
    public const ASSETS = ['logo', 'background'];

    public function update(Business $business, array $files, array $data): Business
    {
        $uploaded = [];
        $replaced = [];
        $changes = [];

        try {
            foreach (self::ASSETS as $asset) {
                if (! isset($files[$asset])) {
                    continue;
                }
                $upload = $this->upload($files[$asset], "sweet-store/businesses/{$business->id}");
                $uploaded[] = $upload['public_id'];

                if ($business->{"{$asset}_public_id"}) {
                    $replaced[] = $business->{"{$asset}_public_id"};
                }
                $changes["{$asset}_url"] = $upload['secure_url'];
                $changes["{$asset}_public_id"] = $upload['public_id'];
            }

            if (array_key_exists('primary_color', $data)) {
                $changes['primary_color'] = $data['primary_color'] ? strtolower($data['primary_color']) : null;
            }

            $business->forceFill($changes)->save();
        } catch (Throwable $e) {
            foreach ($uploaded as $publicId) {
                $this->deleteRemote($publicId);
            }
            throw $e;
        }

        foreach ($replaced as $publicId) {
            $this->deleteRemote($publicId);
        }

        return $business;
    }

    /** Quita el logo o el fondo (vuelve al diseño por defecto). */
    public function remove(Business $business, string $asset): Business
    {
        $publicId = $business->{"{$asset}_public_id"};

        $business->forceFill(["{$asset}_url" => null, "{$asset}_public_id" => null])->save();

        if ($publicId) {
            $this->deleteRemote($publicId);
        }

        return $business;
    }

    /** @return array{secure_url: string, public_id: string} */
    private function upload(UploadedFile $file, string $folder): array
    {
        try {
            $result = app(Cloudinary::class)->uploadApi()->upload($file->getRealPath(), ['folder' => $folder]);
        } catch (Throwable $e) {
            report($e);

            abort(502, 'No se pudo subir la imagen al proveedor de almacenamiento. Intenta de nuevo en unos minutos.');
        }

        return ['secure_url' => $result['secure_url'], 'public_id' => $result['public_id']];
    }

    private function deleteRemote(string $publicId): void
    {
        try {
            app(Cloudinary::class)->uploadApi()->destroy($publicId);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
