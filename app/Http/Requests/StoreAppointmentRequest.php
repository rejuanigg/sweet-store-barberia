<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'barber_id' => 'required|integer|exists:users,id',
            'starts_at' => ['required', 'date', 'after:now', function ($attribute, $value, $fail) {
                $date = \Carbon\Carbon::parse($value);
                if ($date->second !== 0 || $date->minute % 10 !== 0) {
                    $fail('El horario debe ser en intervalos de 10 minutos (ej: 15:00, 15:10).');
                }
            }],
            'notes' => 'nullable|string|max:255',
        ];
    }
}
