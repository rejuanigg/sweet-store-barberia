<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Shop;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class AvailabilityService
{
    /**
     * ¿El intervalo cae completo dentro de alguno de los horarios de trabajo del barbero?
     */
    public function isWithinSchedule(User $barber, CarbonInterface $start, CarbonInterface $end): bool
    {
        if (! $start->isSameDay($end)) {
            return false;
        }

        return $barber->schedules()
            ->where('weekday', $start->dayOfWeek)
            ->where('start_time', '<=', $start->format('H:i:s'))
            ->where('end_time', '>=', $end->format('H:i:s'))
            ->exists();
    }

    /**
     * ¿El barbero ya tiene un turno activo que se superpone con el intervalo?
     */
    public function barberHasConflict(User $barber, CarbonInterface $start, CarbonInterface $end, ?int $ignoreId = null): bool
    {
        return Appointment::query()
            ->where('barber_id', $barber->id)
            ->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
    }

    public function clientHasConflict(User $client, CarbonInterface $start, CarbonInterface $end): bool
    {
        return Appointment::query()
            ->where('client_id', $client->id)
            ->whereIn('status', Appointment::ACTIVE)
            ->where('starts_at', '<', $end)
            ->where('ends_at', '>', $start)
            ->exists();
    }

    public function isAvailable(User $barber, CarbonInterface $start, int $duration = Appointment::DEFAULT_DURATION): bool
    {
        $end = $start->copy()->addMinutes($duration);

        return $barber->is_available
            && $this->isWithinSchedule($barber, $start, $end)
            && ! $this->barberHasConflict($barber, $start, $end);
    }

    /**
     * Barberos del comercio que pueden atender un turno que arranque en $start.
     *
     * @return Collection<int, User>
     */
    public function availableBarbers(Shop $shop, CarbonInterface $start, int $duration = Appointment::DEFAULT_DURATION): Collection
    {
        return $shop->barbers()
            ->where('is_available', true)
            ->with('schedules')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $barber) => $this->isAvailable($barber, $start, $duration))
            ->values();
    }
}
