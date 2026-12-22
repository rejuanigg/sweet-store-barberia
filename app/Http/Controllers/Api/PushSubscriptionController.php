<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/** Suscripciones Web Push del navegador (PushSubscription.toJSON() del frontend). */
class PushSubscriptionController extends Controller
{
    public function publicKey()
    {
        abort_unless(config('webpush.vapid.public_key'), 404, 'Web Push no está configurado.');

        return response()->json(['public_key' => config('webpush.vapid.public_key')]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'endpoint' => 'required|url|max:500',
            'keys.p256dh' => 'required|string',
            'keys.auth' => 'required|string',
            'content_encoding' => 'nullable|in:aesgcm,aes128gcm',
        ]);

        $request->user()->updatePushSubscription(
            $data['endpoint'],
            $data['keys']['p256dh'],
            $data['keys']['auth'],
            $data['content_encoding'] ?? 'aesgcm',
        );

        return response()->json(['message' => 'Suscripción guardada'], 201);
    }

    public function destroy(Request $request)
    {
        $data = $request->validate(['endpoint' => 'required|url']);

        $request->user()->deletePushSubscription($data['endpoint']);

        return response()->noContent();
    }
}
