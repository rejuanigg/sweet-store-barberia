<?php

namespace App\Services;

use App\Events\AppointmentQueueChanged;
use App\Models\Appointment;
use App\Models\User;
use App\Notifications\AppointmentNotice;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentService
{
    /** Transiciones de estado permitidas. */
    private const TRANSITIONS = [
        'pending' => ['confirmed', 'cancelled'],
        'confirmed' => ['in_progress', 'cancelled', 'no_show'],
        'in_progress' => ['completed'],
    ];

    public function __construct(private AvailabilityService $availability)
    {
    }

    public function create(User $client, User $barber, CarbonInterface $startsAt, ?string $notes): Appointment
    {
        return DB::transaction(function () use ($client, $barber, $startsAt, $notes) {
            // Serializa las reservas del mismo barbero para evitar turnos superpuestos.
            User::whereKey($barber->id)->lockForUpdate()->first();

            $duration = Appointment::DEFAULT_DURATION;
            $end = $startsAt->copy()->addMinutes($duration);

            if (! $barber->is_available) {
                $this->fail('barber_id', 'El barbero no está recibiendo turnos en este momento.');
            }
            if (! $this->availability->isWithinSchedule($barber, $startsAt, $end)) {
                $this->fail('starts_at', 'El barbero no trabaja en ese horario.');
            }
            if ($this->availability->barberHasConflict($barber, $startsAt, $end)) {
                $this->fail('starts_at', 'El barbero ya tiene un turno en ese horario.');
            }
            if ($this->availability->clientHasConflict($client, $startsAt, $end)) {
                $this->fail('starts_at', 'Ya tienes otro turno en ese horario.');
            }

            $appointment = Appointment::create([
                'shop_id' => $barber->shop_id,
                'barber_id' => $barber->id,
                'client_id' => $client->id,
                'starts_at' => $startsAt,
                'duration_minutes' => $duration,
                'status' => 'pending',
                'notes' => $notes,
            ]);

            $barber->notify(new AppointmentNotice($appointment->setRelation('client', $client), 'requested'));
            AppointmentQueueChanged::dispatch($appointment);

            return $appointment;
        });
    }

    /**
     * Cambia el estado respetando las transiciones válidas.
     * Al confirmar, el barbero puede fijar la duración estimada.
     */
    public function changeStatus(Appointment $appointment, string $status, ?int $duration = null): Appointment
    {
        return DB::transaction(function () use ($appointment, $status, $duration) {
            $this->lockBarber($appointment);
            $appointment->refresh();

            if (! in_array($status, self::TRANSITIONS[$appointment->status] ?? [], true)) {
                $this->fail('status', "No se puede pasar de {$appointment->status} a {$status}.");
            }

            if ($duration !== null && $status !== 'confirmed') {
                $this->fail('duration_minutes', 'La duración solo se puede fijar al confirmar; luego usa el endpoint de duración.');
            }

            if ($status === 'in_progress') {
                $busy = Appointment::where('barber_id', $appointment->barber_id)
                    ->where('status', 'in_progress')->exists();
                if ($busy) {
                    $this->fail('status', 'El barbero ya tiene un turno en curso.');
                }
                $appointment->started_at = now();
            }

            if (in_array($status, ['completed', 'cancelled', 'no_show'], true)) {
                $appointment->finished_at = now();
            }

            $appointment->status = $status;
            $appointment->save();

            $shifted = $duration !== null ? $this->setDuration($appointment, $duration) : collect();

            $appointment->refresh();

            $kind = ['confirmed' => 'confirmed', 'in_progress' => 'started', 'cancelled' => 'cancelled_by_shop', 'no_show' => 'no_show'][$status] ?? null;
            if ($kind) {
                $appointment->client->notify(new AppointmentNotice($appointment, $kind));
            }
            $this->announce($appointment, $shifted);

            return $appointment;
        });
    }

    /**
     * Fija la duración total ($duration) o la aumenta en $extend minutos (de a 10).
     * Los turnos posteriores que queden superpuestos se corren hacia adelante.
     */
    public function adjustDuration(Appointment $appointment, ?int $duration, ?int $extend): Appointment
    {
        return DB::transaction(function () use ($appointment, $duration, $extend) {
            $this->lockBarber($appointment);
            $appointment->refresh();

            if (! $appointment->isActive()) {
                $this->fail('status', 'Solo se puede modificar la duración de un turno activo.');
            }

            $new = $duration ?? $appointment->duration_minutes + $extend;

            if ($new > Appointment::MAX_DURATION) {
                $this->fail('duration_minutes', 'La duración máxima es de '.Appointment::MAX_DURATION.' minutos.');
            }

            $changed = $new !== $appointment->duration_minutes;
            $shifted = $this->setDuration($appointment, $new);

            $appointment->refresh();

            if ($changed) {
                $appointment->client->notify(new AppointmentNotice($appointment, 'duration_changed'));
            }
            $this->announce($appointment, $shifted);

            return $appointment;
        });
    }

    public function cancelByClient(Appointment $appointment): Appointment
    {
        return DB::transaction(function () use ($appointment) {
            $appointment->refresh();

            if (! in_array($appointment->status, ['pending', 'confirmed'], true)) {
                $this->fail('status', 'Solo se pueden cancelar turnos pendientes o confirmados.');
            }

            $appointment->update(['status' => 'cancelled', 'finished_at' => now()]);

            $appointment->barber->notify(new AppointmentNotice($appointment, 'cancelled_by_client'));
            $this->announce($appointment, collect());

            return $appointment;
        });
    }

    /** @return Collection<int, Appointment> turnos que se corrieron */
    private function setDuration(Appointment $appointment, int $minutes): Collection
    {
        $appointment->duration_minutes = $minutes;
        $appointment->save();

        return $this->pushFollowingAppointments($appointment);
    }

    /**
     * Avisa a los clientes cuyo turno se corrió y refresca en vivo la cola del barbero.
     *
     * @param Collection<int, array{0: Appointment, 1: string}> $shifted
     */
    private function announce(Appointment $appointment, Collection $shifted): void
    {
        foreach ($shifted as [$next, $previousTime]) {
            $next->client->notify(new AppointmentNotice($next, 'rescheduled', ['previous_time' => $previousTime]));
        }

        AppointmentQueueChanged::dispatch($appointment);
    }

    /**
     * Si el turno ahora termina después de que empieza el siguiente, lo corre
     * (y a los que le siguen en cadena). Los huecos libres absorben el retraso.
     *
     * @return Collection<int, array{0: Appointment, 1: string}> turno corrido y su horario anterior
     */
    private function pushFollowingAppointments(Appointment $appointment): Collection
    {
        $shifted = collect();
        $cursor = $appointment->ends_at;

        $following = Appointment::query()
            ->where('barber_id', $appointment->barber_id)
            ->whereIn('status', ['pending', 'confirmed'])
            ->where('id', '!=', $appointment->id)
            ->where('starts_at', '>=', $appointment->starts_at)
            ->orderBy('starts_at')
            ->get();

        foreach ($following as $next) {
            if ($next->starts_at->gte($cursor)) {
                break;
            }
            $previousTime = $next->starts_at->copy()->timezone(config('app.timezone'))->format('H:i');

            $next->starts_at = $cursor->copy();
            $next->reminder_sent_at = null;   // el recordatorio debe ser para el nuevo horario
            $next->save();
            $cursor = $next->ends_at;

            $shifted->push([$next->load('client', 'barber'), $previousTime]);
        }

        return $shifted;
    }

    private function lockBarber(Appointment $appointment): void
    {
        User::whereKey($appointment->barber_id)->lockForUpdate()->first();
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
