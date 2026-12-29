<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A worker brought in on a VDR batch, and no longer active in Labour, can come again on the same passport: as a new
 * candidate, while their first record stays with the batch they came in. Who may have a passport no. is checked by
 * VdrBiodata as a candidate is saved. Labour looks for them by it among the batches' workers (Worker::cameBackTo()), up
 * to 500 for a status file, so it is indexed there too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_biodata', function (Blueprint $table) {
            $table->dropUnique(['passport_no']);
            $table->index('passport_no');
        });
        Schema::table('vdr_batch_workers', fn (Blueprint $table) => $table->index('passport_no'));
    }

    /**
     * Refused once someone has come again: two of the candidates then have one passport no. The unique index comes first,
     * so a rollback refused leaves the table as it was.
     */
    public function down(): void
    {
        Schema::table('vdr_biodata', function (Blueprint $table) {
            $table->unique('passport_no');
            $table->dropIndex(['passport_no']);
        });
        Schema::table('vdr_batch_workers', fn (Blueprint $table) => $table->dropIndex(['passport_no']));
    }
};
