<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Una barbería (la marca). Agrupa sus sucursales (shops) y a sus owners. */
class Business extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'slug'];

    /** Datos de personalización que usa el frontend para vestir el sitio. */
    public function branding(): array
    {
        return [
            'logo_url' => $this->logo_url,
            'background_url' => $this->background_url,
            'primary_color' => $this->primary_color,
        ];
    }

    public function shops(): HasMany
    {
        return $this->hasMany(Shop::class);
    }

    public function owners(): HasMany
    {
        return $this->hasMany(User::class)->where('role', 'owner');
    }
}
