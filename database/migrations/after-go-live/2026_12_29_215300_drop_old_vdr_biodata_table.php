<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes for good the biodata VDR > Candidates kept until 29 Dec 2026 (old_vdr_biodata): of those in a batch, which their
 * batch has too, and of those never applied for, which nothing else has.
 *
 * It is in a folder of its own so that a plain "php artisan migrate" never runs it. Once the batches on the server are
 * checked in SKIM, and the database backed up:
 *
 *     php artisan migrate --path=database/migrations/after-go-live
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('old_vdr_biodata');
    }

    /** There is nothing to bring back but the backup taken before it. */
    public function down(): void
    {
        throw new RuntimeException('The old biodata was deleted for good: restore the backup taken before that to have it again.');
    }
};
