<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Shop extends Model
{
    use HasFactory;

    protected $fillable = ['business_id', 'name', 'slug', 'address', 'phone'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function barbers(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'employed');
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
