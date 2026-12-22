<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Formato internacional E.164, ej: +5491122334455 (WhatsApp / SMS).
            $table->string('phone', 20)->nullable()->after('email');
            $table->json('notification_preferences')->nullable()->after('is_available');
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->dateTime('reminder_sent_at')->nullable()->after('finished_at');
            $table->index(['status', 'starts_at', 'reminder_sent_at'], 'appointments_reminder_index');
        });
    }

    public function down(): void
    {
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex('appointments_reminder_index');
            $table->dropColumn('reminder_sent_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone', 'notification_preferences']);
        });
    }
};
