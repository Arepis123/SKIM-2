<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The outsource renewal asks its workers' contractors about their runaway workers too, when their ePass goes to e-CLAB
 * (the user, 23 Dec 2026): a check is in a PLKS renewal or an outsource renewal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runaway_checks', function (Blueprint $table) {
            $table->foreignId('outsource_renewal_id')->nullable()->after('permit_renewal_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('runaway_checks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('outsource_renewal_id');
        });
    }
};
