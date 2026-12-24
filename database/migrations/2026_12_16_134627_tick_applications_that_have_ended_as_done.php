<?php

use App\Models\ActivityLog;
use App\Models\LocalTransfer;
use App\Models\PermitRenewal;
use App\Models\VdrBatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * CLAB's rule: a VDR batch, PLKS renewal or local transfer is ticked as done when its last step is taken. This ticks
 * those that ended before that, as if when they ended: by whoever took the last step, with what it recorded as the
 * remark (CanBeMarkedDone::closeOffEnded()). Run it after the migration that adds the done columns. Not written to the
 * Activity Logs: no one's doing, and its table is only added by a later migration.
 *
 * Runs only where there are applications: on a new database (and in tests) it is skipped, so later changes to the
 * models never break this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        $hasApplications = collect(['vdr_batches', 'permit_renewals', 'local_transfers'])
            ->contains(fn (string $table): bool => DB::table($table)->exists());

        if (! $hasApplications) {
            return;
        }

        ActivityLog::withoutRecording(function (): void {
            VdrBatch::closeOffEnded();
            PermitRenewal::closeOffEnded();
            LocalTransfer::closeOffEnded();
        });
    }

    /** Nothing to undo: rolling back the done columns' migration takes every tick away. */
    public function down(): void {}
};
