<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use NotificationChannels\WebPush\HasPushSubscriptions;


#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;
    use HasApiTokens;
    use HasPushSubscriptions;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_available' => 'boolean',
            'notification_preferences' => 'array',
        ];
    }

    public function orders():HasMany
    {
        return $this->hasMany(Order::class);
    }

    public const DEFAULT_NOTIFICATION_PREFERENCES = [
        'email' => true,
        'push' => true,
        'whatsapp' => false,
        'sms' => false,
    ];

    /** Canales externos que el usuario eligió (los que no definió usan el valor por defecto). */
    public function notificationPreferences(): array
    {
        return array_merge(self::DEFAULT_NOTIFICATION_PREFERENCES, $this->notification_preferences ?? []);
    }

    /** ¿Puede administrar esta sucursal? El owner, las de su barbería; el gerente, la suya. */
    public function managesShop(Shop $shop): bool
    {
        return match ($this->role) {
            'owner' => $this->business_id && $this->business_id === $shop->business_id,
            'manager' => $this->shop_id && $this->shop_id === $shop->id,
            default => false,
        };
    }

    /** La barbería a la que pertenece, directa (owner) o por su sucursal (gerente, barbero). */
    public function resolveBusiness(): ?Business
    {
        if ($this->business_id) {
            return $this->business;
        }

        return $this->shop_id ? $this->shop?->business : null;
    }

    public function belongsToBusiness(int $businessId): bool
    {
        return $this->resolveBusiness()?->id === $businessId;
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(BarberSchedule::class, 'barber_id');
    }

    public function barberAppointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'barber_id');
    }

    public function clientAppointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'client_id');
    }

    public function califications():HasMany
    {
        return $this->hasMany(Calification::class);
    }

    protected $fillable = [
        'name',
        'email',
        'password',
        'role'
    ];

}
