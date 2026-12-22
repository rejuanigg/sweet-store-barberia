<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Image extends Model
{
    public function product():BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    protected $fillable = [
        'product_id',
        'image',
        // `public_id` is the identifier Cloudinary returns on upload. We must
        // persist it so we can later delete or replace the exact remote asset.
        // It was missing from `$fillable`, so `Image::create()` silently dropped
        // it and every stored row ha
        //
        //d `public_id = null` -> orphaned uploads that
        // could never be cleaned up.
        'public_id',
    ];
}
