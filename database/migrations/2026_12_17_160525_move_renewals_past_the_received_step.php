<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The renewal approval chain no longer has Operation's Received by Operation step (PermitRenewal::APPROVAL_STEPS):
 * renewals waiting there now wait for Operation's next step, Mark as processed. Their history keeps the old step.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('permit_renewals')
            ->where('status', 'in_approval')
            ->where('approval_step', 'received')
            ->update(['approval_step' => 'processed']);
    }

    /** Which renewals were waiting at the old step isn't kept: they stay at Mark as processed. */
    public function down(): void {}
};
