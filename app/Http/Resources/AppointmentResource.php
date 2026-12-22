<?php

namespace App\Http\Resources;

use App\Models\Appointment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Appointment */
class AppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $active = $this->isActive();

        return [
            'id' => $this->id,
            'shop_id' => $this->shop_id,
            'shop' => $this->whenLoaded('shop', fn () => ['id' => $this->shop->id, 'name' => $this->shop->name, 'address' => $this->shop->address]),
            'status' => $this->status,
            'starts_at' => $this->starts_at->toIso8601String(),
            'ends_at' => $this->ends_at->toIso8601String(),
            'duration_minutes' => $this->duration_minutes,
            'notes' => $this->notes,
            'barber' => ['id' => $this->barber_id, 'name' => $this->whenLoaded('barber', fn () => $this->barber->name)],
            'client' => ['id' => $this->client_id, 'name' => $this->whenLoaded('client', fn () => $this->client->name)],
            // Para que el cliente espere sin hacer fila: cuánto falta y cuántos hay antes.
            'minutes_until_start' => $active ? max(0, (int) now()->diffInMinutes($this->starts_at, false)) : null,
            'people_ahead' => $this->status === 'in_progress' ? 0 : ($active ? $this->peopleAhead() : null),
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
        ];
    }

    private function peopleAhead(): int
    {
        return Appointment::where('barber_id', $this->barber_id)
            ->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', '<', $this->starts_at)
            ->count();
    }
}
