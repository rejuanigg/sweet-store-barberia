<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Appointment extends Model
{
    use HasFactory;

    public const ACTIVE = ['pending', 'confirmed', 'in_progress'];
    public const CLOSED = ['completed', 'cancelled', 'no_show'];

    /** Duración por defecto hasta que el barbero ajuste su estimación. */
    public const DEFAULT_DURATION = 30;
    public const MIN_DURATION = 10;
    public const MAX_DURATION = 240;
    public const STEP = 10;

    protected $fillable = [
        'shop_id', 'barber_id', 'client_id', 'starts_at', 'ends_at',
        'duration_minutes', 'status', 'notes', 'started_at', 'finished_at', 'reminder_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // ends_at siempre se deriva de starts_at + duration_minutes.
        static::saving(function (Appointment $appointment) {
            $appointment->ends_at = $appointment->starts_at->copy()->addMinutes($appointment->duration_minutes);
        });
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function barber(): BelongsTo
    {
        return $this->belongsTo(User::class, 'barber_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }
}
