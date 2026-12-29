<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A VDR batch rejected in approval may give its quota places back as it is closed off: when, and who chose so.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->timestamp('places_released_at')->nullable();
            $table->string('places_released_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->dropColumn(['places_released_at', 'places_released_by']);
        });
    }
};
