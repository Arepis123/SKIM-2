<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Once Operation process a renewal, its workers are Renewal In-Progress (PermitRenewalWorker::markInProgress): the
 * status and substatus each had before, to put back if they leave the renewal without a new permit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_renewal_workers', function (Blueprint $table) {
            $table->string('status_before')->nullable()->after('outcome_note');
            $table->string('substatus_before')->nullable()->after('status_before');
        });
    }

    public function down(): void
    {
        Schema::table('permit_renewal_workers', function (Blueprint $table) {
            $table->dropColumn(['status_before', 'substatus_before']);
        });
    }
};
