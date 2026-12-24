<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The CIDB Green Card no. is no longer kept for a worker (removed at the user's request, 23 Dec 2026). Legacy never
 * held the number (workers.wkr_greencard is a 1/0 flag), so a worker is registered when the card has an expiry date.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn('green_card_no');
        });
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->string('green_card_no')->nullable()->after('kwsp_no');
        });
    }
};
