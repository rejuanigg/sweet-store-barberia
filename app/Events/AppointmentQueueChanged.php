<?php

namespace App\Events;

use App\Models\Appointment;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Se emite cuando cambia la cola de un barbero. Avisa al barbero, a los owners de
 * la barbería y a los clientes con turno activo para que vuelvan a pedir sus
 * datos (people_ahead y minutes_until_start cambian aunque el turno propio no).
 * Solo lleva el id del barbero: nunca datos de otros clientes.
 */
class AppointmentQueueChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public bool $afterCommit = true;

    public function __construct(public Appointment $appointment)
    {
    }

    public function broadcastOn(): array
    {
        $a = $this->appointment;

        $clientIds = Appointment::where('barber_id', $a->barber_id)
            ->whereIn('status', Appointment::ACTIVE)
            ->pluck('client_id')
            ->push($a->client_id);

        $owners = \App\Models\User::where('role', 'owner')
            ->where('business_id', $a->shop()->value('business_id'))
            ->pluck('id');

        $managers = \App\Models\User::where('role', 'manager')->where('shop_id', $a->shop_id)->pluck('id');

        return $clientIds->merge($owners)->merge($managers)->push($a->barber_id)->unique()
            ->map(fn ($id) => new PrivateChannel("App.Models.User.$id"))
            ->values()
            ->all();
    }

    public function broadcastAs(): string
    {
        return 'appointment.queue.changed';
    }

    public function broadcastWith(): array
    {
        return ['barber_id' => $this->appointment->barber_id];
    }
}
