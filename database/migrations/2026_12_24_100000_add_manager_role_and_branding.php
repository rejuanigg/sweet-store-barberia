<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gerente: administra una sola sucursal (users.shop_id).
        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['owner', 'manager', 'employed', 'client'])->change();
        });

        // Identidad visual de la barbería. Los *_public_id permiten borrar el archivo remoto.
        Schema::table('businesses', function (Blueprint $table) {
            $table->string('logo_url', 500)->nullable()->after('slug');
            $table->string('logo_public_id')->nullable()->after('logo_url');
            $table->string('background_url', 500)->nullable()->after('logo_public_id');
            $table->string('background_public_id')->nullable()->after('background_url');
            $table->string('primary_color', 7)->nullable()->after('background_public_id');
        });
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['logo_url', 'logo_public_id', 'background_url', 'background_public_id', 'primary_color']);
        });

        // Un gerente vuelve a ser barbero de su sucursal.
        DB::table('users')->where('role', 'manager')->update(['role' => 'employed']);

        Schema::table('users', function (Blueprint $table) {
            $table->enum('role', ['owner', 'employed', 'client'])->change();
        });
    }
};
