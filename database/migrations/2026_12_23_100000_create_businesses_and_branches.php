<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Una barbería (businesses) puede tener varias sucursales (shops).
 * El owner administra toda la marca (users.business_id); cada barbero pertenece
 * a una sucursal (users.shop_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('businesses', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->timestamps();
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->foreignId('business_id')->nullable()->after('id')->constrained('businesses')->cascadeOnDelete();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('business_id')->nullable()->after('shop_id')->constrained('businesses')->nullOnDelete();
        });

        // Datos existentes: cada comercio actual pasa a ser una marca con una sucursal.
        DB::table('shops')->orderBy('id')->each(function ($shop) {
            $businessId = DB::table('businesses')->insertGetId([
                'name' => $shop->name,
                'slug' => $shop->slug,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('shops')->where('id', $shop->id)->update(['business_id' => $businessId]);

            // El owner deja de colgar de una sucursal y pasa a la marca.
            DB::table('users')->where('role', 'owner')->where('shop_id', $shop->id)
                ->update(['business_id' => $businessId, 'shop_id' => null]);
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->unsignedBigInteger('business_id')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        // El owner vuelve a colgar de la primera sucursal de su marca.
        DB::table('users')->where('role', 'owner')->whereNotNull('business_id')->orderBy('id')->each(function ($user) {
            $shop = DB::table('shops')->where('business_id', $user->business_id)->orderBy('id')->first();
            if ($shop) {
                DB::table('users')->where('id', $user->id)->update(['shop_id' => $shop->id]);
            }
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_id');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->dropConstrainedForeignId('business_id');
        });

        Schema::dropIfExists('businesses');
    }
};
