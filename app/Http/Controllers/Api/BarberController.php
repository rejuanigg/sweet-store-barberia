<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\BarberResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Panel del barbero: su horario semanal y si recibe turnos. */
class BarberController extends Controller
{
    public function schedule(Request $request)
    {
        return new BarberResource($request->user()->load('schedules'));
    }

    /** Reemplaza el horario semanal completo. */
    public function updateSchedule(Request $request)
    {
        $data = $request->validate([
            'schedules' => 'present|array|max:42',
            'schedules.*.weekday' => 'required|integer|between:0,6',
            'schedules.*.start_time' => 'required|date_format:H:i',
            'schedules.*.end_time' => 'required|date_format:H:i|after:schedules.*.start_time',
        ]);

        $this->assertNoOverlaps($data['schedules']);

        $barber = $request->user();

        DB::transaction(function () use ($barber, $data) {
            $barber->schedules()->delete();
            $barber->schedules()->createMany($data['schedules']);
        });

        return new BarberResource($barber->load('schedules'));
    }

    public function updateAvailability(Request $request)
    {
        $data = $request->validate(['is_available' => 'required|boolean']);

        $barber = $request->user();
        $barber->is_available = $data['is_available'];
        $barber->save();

        return new BarberResource($barber);
    }

    private function assertNoOverlaps(array $schedules): void
    {
        $byDay = collect($schedules)->groupBy('weekday');

        foreach ($byDay as $blocks) {
            $sorted = $blocks->sortBy('start_time')->values();
            for ($i = 1; $i < $sorted->count(); $i++) {
                if ($sorted[$i]['start_time'] < $sorted[$i - 1]['end_time']) {
                    throw ValidationException::withMessages([
                        'schedules' => 'Hay franjas horarias superpuestas el mismo día.',
                    ]);
                }
            }
        }
    }
}
