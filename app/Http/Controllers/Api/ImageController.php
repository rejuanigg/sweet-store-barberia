<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreImageRequest;
use App\Http\Requests\UpdateImageRequest;
use App\Http\Resources\ImageResource;
use App\Models\Image;
use App\Services\ImageService;

class ImageController extends Controller
{
    // The controller no longer builds a Cloudinary client. It only wires the
    // HTTP request to the ImageService, which owns all storage-provider logic
    // (upload, replace, delete, and the error handling around each).
    public function __construct(
        private ImageService $service
    ) {}

    public function index()
    {
        $myImages = Image::all();

        return ImageResource::collection($myImages);
    }

    public function store(StoreImageRequest $request)
    {
        // Hand the validated fields and the uploaded file to the service. Any
        // Cloudinary failure is turned into a 502 there; a DB failure after a
        // successful upload triggers automatic cleanup of the orphan asset.
        $newImage = $this->service->store(
            $request->validated(),
            $request->file('image')
        );

        return (new ImageResource($newImage))
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateImageRequest $request, Image $image)
    {
        // The service uploads the new file, repoints this row at it, and then
        // deletes the previously stored Cloudinary asset (best-effort) so we no
        // longer leak the old image on every update.
        $editImage = $this->service->update(
            $image,
            $request->validated(),
            $request->file('image')
        );

        return (new ImageResource($editImage))
            ->response()
            ->setStatusCode(200);
    }

    public function destroy(Image $image)
    {
        // Deletes the DB row first, then the remote asset (best-effort).
        $this->service->destroy($image);

        return response()->noContent();
    }
}
