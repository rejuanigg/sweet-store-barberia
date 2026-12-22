<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Appointment> */
class AppointmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'shop_id' => Shop::factory(),
            'barber_id' => User::factory()->state(['role' => 'employed']),
            'client_id' => User::factory()->state(['role' => 'client']),
            'starts_at' => now()->addDay()->setTime(11, 0),
            'duration_minutes' => Appointment::DEFAULT_DURATION,
            'status' => 'pending',
        ];
    }
}
