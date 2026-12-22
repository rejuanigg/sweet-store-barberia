<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BarberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'shop_id' => $this->shop_id,
            'is_available' => $this->is_available,
            'schedules' => $this->whenLoaded('schedules', fn () => $this->schedules
                ->sortBy(['weekday', 'start_time'])
                ->map(fn ($s) => [
                    'weekday' => $s->weekday,
                    'start_time' => substr($s->start_time, 0, 5),
                    'end_time' => substr($s->end_time, 0, 5),
                ])->values()),
        ];
    }
}
