<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Biometric registered" is no longer kept for a worker (removed at the user's request, 17 Dec 2026). Legacy's
 * closest field is workers.wkr_biogreencard, a flag on the green card.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn('biometric_registered');
        });
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->boolean('biometric_registered')->default(false)->after('green_card_expires_at');
        });
    }
};
