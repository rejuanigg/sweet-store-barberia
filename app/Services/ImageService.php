<?php

namespace App\Services;

use App\Models\Image;
use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Throwable;

class ImageService
{
    // Memoised Cloudinary client. Resolved on first use via cloudinary(), not in
    // the constructor — see that method for why lazy resolution matters here.
    private ?Cloudinary $cloudinary = null;

    /**
     * Resolve the shared Cloudinary client lazily.
     *
     * `new Cloudinary()` throws when `cloud_name` is missing. If we injected it in
     * the constructor, that exception would fire for EVERY image endpoint the
     * moment the container built this service — including `GET /images` and
     * `DELETE /images/{id}` on a row that has no remote asset, neither of which
     * needs Cloudinary at all. Resolving on demand keeps those paths working when
     * the integration is not configured, and any resolution failure that does
     * happen during an upload/delete is caught by the callers below.
     */
    private function cloudinary(): Cloudinary
    {
        return $this->cloudinary ??= app(Cloudinary::class);
    }

    /**
     * Upload a new image and create its database row.
     *
     * Order of operations matters: we upload FIRST, then write the DB row. If the
     * DB write fails we have already spent an upload, so we compensate by deleting
     * the just-uploaded remote asset. That keeps Cloudinary and our database in
     * sync even when the second step blows up.
     */
    public function store(array $data, UploadedFile $file): Image
    {
        // Step 1: push the binary to Cloudinary. Throws (handled below) on failure.
        $upload = $this->upload($file);

        try {
            // Step 2: persist the row that points at the freshly uploaded asset.
            return Image::create([
                'product_id' => $data['product_id'],
                'image'      => $upload['secure_url'],
                'public_id'  => $upload['public_id'],
            ]);
        } catch (Throwable $e) {
            // The upload succeeded but the DB insert did not. Roll back the side
            // effect we cannot wrap in a DB transaction: remove the orphan upload.
            $this->deleteRemote($upload['public_id']);

            // Re-throw so the framework still returns a 500 and logs the real cause.
            throw $e;
        }
    }

    /**
     * Replace the binary behind an existing image row.
     *
     * We remember the previous `public_id` before overwriting it, upload the new
     * file, update the row, and only then delete the old remote asset. Deleting
     * the old asset is best-effort: the DB is already consistent at that point, so
     * a failure there must not fail the request (it is just logged for later).
     */
    public function update(Image $image, array $data, UploadedFile $file): Image
    {
        // Capture the asset we are about to replace so we can delete it afterwards.
        $previousPublicId = $image->public_id;

        // Step 1: upload the replacement file.
        $upload = $this->upload($file);

        try {
            // Step 2: point the existing row at the new asset. `product_id` is
            // optional on update, so fall back to the current value when absent.
            $image->update([
                'product_id' => $data['product_id'] ?? $image->product_id,
                'image'      => $upload['secure_url'],
                'public_id'  => $upload['public_id'],
            ]);
        } catch (Throwable $e) {
            // Same compensation as in store(): the new upload is now an orphan.
            $this->deleteRemote($upload['public_id']);

            throw $e;
        }

        // Step 3: the row no longer references the old asset — remove it so we do
        // not leak storage. Best-effort only (see deleteRemote()).
        if ($previousPublicId) {
            $this->deleteRemote($previousPublicId);
        }

        return $image;
    }

    /**
     * Delete an image row and its remote asset.
     *
     * We delete the DB row FIRST. If we deleted the remote asset first and the DB
     * delete then failed, we would be left with a row pointing at a missing image
     * (a broken URL for clients). The reverse failure — row gone, remote asset
     * left behind — is only a storage leak, and it is logged so it can be reaped.
     */
    public function destroy(Image $image): void
    {
        $publicId = $image->public_id;

        $image->delete();

        if ($publicId) {
            $this->deleteRemote($publicId);
        }
    }

    /**
     * Send one file to Cloudinary and normalise the response.
     *
     * On any failure we log the original exception and abort with 502 Bad Gateway:
     * the request itself was valid, but an upstream dependency we depend on failed.
     * Previously this call had no try/catch, so a Cloudinary outage surfaced as an
     * unhandled 500 with a raw stack trace.
     *
     * @return array{secure_url: string, public_id: string}
     */
    private function upload(UploadedFile $file): array
    {
        try {
            $result = $this->cloudinary()->uploadApi()->upload($file->getRealPath());
        } catch (Throwable $e) {
            // Covers ApiError (auth/rate-limit/bad-request from Cloudinary) as well
            // as lower-level HTTP/transport failures thrown by the SDK's client.
            report($e);

            abort(502, 'No se pudo subir la imagen al proveedor de almacenamiento. Intentá de nuevo en unos minutos.');
        }

        return [
            'secure_url' => $result['secure_url'],
            'public_id'  => $result['public_id'],
        ];
    }

    /**
     * Best-effort deletion of a remote asset.
     *
     * This is only ever called for cleanup after the database is already in its
     * desired state, so a failure here must never bubble up to the client. We
     * swallow the exception and hand it to `report()` so an orphaned asset can be
     * found and removed later (e.g. by a scheduled reconciliation job).
     */
    private function deleteRemote(string $publicId): void
    {
        try {
            $this->cloudinary()->uploadApi()->destroy($publicId);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
