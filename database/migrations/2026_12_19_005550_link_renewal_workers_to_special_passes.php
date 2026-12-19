<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A worker in a renewal is linked to their Special Pass (the user, 19 Dec 2026), so staff see it on the application: the
 * pass they already had when the renewal was keyed in, or the one applied for from the renewal (asked early, or when
 * the worker is put on hold for a Special Pass at the submission to JIM). Renewals keyed in before keep no link.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_renewal_workers', function (Blueprint $table) {
            $table->foreignId('special_pass_id')->nullable()->after('worker_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('permit_renewal_workers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('special_pass_id');
        });
    }
};
