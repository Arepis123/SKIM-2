<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A worker handed over who leaves before their work permit (PLKS) is issued: since when none will come, and why. Their
 * batch no longer waits for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->date('no_plks_at')->nullable()->after('plks_printed_at');
            $table->string('no_plks_reason')->nullable()->after('no_plks_at');
        });
    }

    public function down(): void
    {
        Schema::table('vdr_batch_workers', fn (Blueprint $table) => $table->dropColumn(['no_plks_at', 'no_plks_reason']));
    }
};
