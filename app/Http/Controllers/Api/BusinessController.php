<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BusinessResource;
use App\Models\Business;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BusinessController extends Controller
{
    public function index()
    {
        return BusinessResource::collection(Business::with('shops')->orderBy('name')->paginate(15));
    }

    public function show(Business $business)
    {
        return new BusinessResource($business->load('shops'));
    }

    /** Un owner sin barbería crea la suya y queda asociado a ella. */
    public function store(Request $request)
    {
        $user = $request->user();
        abort_if($user->business_id, 422, 'Ya administras una barbería.');

        $data = $request->validate(['name' => 'required|string|max:100']);

        $business = DB::transaction(function () use ($data, $user) {
            $slug = Str::slug($data['name']);
            if (Business::where('slug', $slug)->exists()) {
                $slug .= '-'.Str::lower(Str::random(5));
            }

            $business = Business::create($data + ['slug' => $slug]);
            $user->business_id = $business->id;
            $user->save();

            return $business;
        });

        return (new BusinessResource($business))->response()->setStatusCode(201);
    }

    public function update(Request $request, Business $business)
    {
        abort_unless($request->user()->business_id === $business->id, 403, 'No Autorizado');

        $business->update($request->validate(['name' => 'required|string|max:100']));

        return new BusinessResource($business->load('shops'));
    }
}
