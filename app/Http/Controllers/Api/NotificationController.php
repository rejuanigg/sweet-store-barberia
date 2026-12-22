<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Notifications\Channels\TwilioChannel;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends Controller
{
    /** GET /api/notifications?unread=1 */
    public function index(Request $request)
    {
        $user = $request->user();

        $query = $request->boolean('unread') ? $user->unreadNotifications() : $user->notifications();
        $page = $query->paginate(20);

        return response()->json([
            'data' => $page->getCollection()->map(fn (DatabaseNotification $n) => $this->format($n))->values(),
            'unread_count' => $user->unreadNotifications()->count(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function markAsRead(Request $request, string $id)
    {
        $notification = $request->user()->notifications()->findOrFail($id);
        $notification->markAsRead();

        return response()->json(['data' => $this->format($notification)]);
    }

    public function markAllAsRead(Request $request)
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json(['message' => 'Notificaciones marcadas como leídas']);
    }

    public function preferences(Request $request)
    {
        return $this->preferencesResponse($request);
    }

    /** PATCH /api/notification-preferences {email?, push?, whatsapp?, sms?, phone?} */
    public function updatePreferences(Request $request)
    {
        $data = $request->validate([
            'email' => 'sometimes|boolean',
            'push' => 'sometimes|boolean',
            'whatsapp' => 'sometimes|boolean',
            'sms' => 'sometimes|boolean',
            'phone' => ['sometimes', 'nullable', 'regex:/^\+[1-9]\d{7,14}$/'],
        ], [
            'phone.regex' => 'El teléfono debe estar en formato internacional, ej: +5491122334455.',
        ]);

        $user = $request->user();
        $phone = array_key_exists('phone', $data) ? $data['phone'] : $user->phone;

        $wantsPhoneChannel = ($data['whatsapp'] ?? $user->notificationPreferences()['whatsapp'])
            || ($data['sms'] ?? $user->notificationPreferences()['sms']);

        if ($wantsPhoneChannel && ! $phone) {
            abort(422, 'Para recibir WhatsApp o SMS debes cargar tu teléfono.');
        }

        $user->phone = $phone;
        $user->notification_preferences = array_merge(
            $user->notificationPreferences(),
            collect($data)->only(['email', 'push', 'whatsapp', 'sms'])->all()
        );
        $user->save();

        return $this->preferencesResponse($request);
    }

    private function preferencesResponse(Request $request)
    {
        $user = $request->user();

        return response()->json(['data' => [
            ...$user->notificationPreferences(),
            'phone' => $user->phone,
            // Qué canales están realmente disponibles en este servidor.
            'available' => [
                'push' => (bool) config('webpush.vapid.public_key'),
                'whatsapp' => TwilioChannel::isConfigured('whatsapp'),
                'sms' => TwilioChannel::isConfigured('sms'),
            ],
        ]]);
    }

    private function format(DatabaseNotification $n): array
    {
        return [
            'id' => $n->id,
            'kind' => $n->data['kind'] ?? null,
            'title' => $n->data['title'] ?? null,
            'body' => $n->data['body'] ?? null,
            'appointment_id' => $n->data['appointment_id'] ?? null,
            'starts_at' => $n->data['starts_at'] ?? null,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at->toIso8601String(),
        ];
    }
}
