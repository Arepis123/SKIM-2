<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each VDR worker's own dates, for the VDR dashboard: when their Calling Visa (CV) was printed, when their eVisa was
 * submitted and printed, and when their work permit (PLKS) was printed. CVs and PLKS were recorded for a whole batch at
 * once until now, so each worker who has one gets their batch's date. There were no eVisa dates before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->date('cv_printed_at')->nullable();
            $table->date('evisa_submitted_at')->nullable();
            $table->date('evisa_printed_at')->nullable();
            $table->date('plks_printed_at')->nullable();
        });

        $batchDate = fn (string $column) => DB::raw("(select {$column} from vdr_batches where vdr_batches.id = vdr_batch_workers.vdr_batch_id)");
        DB::table('vdr_batch_workers')->whereNotNull('cv_receipt_no')->update(['cv_printed_at' => $batchDate('visa_approved_at')]);
        DB::table('vdr_batch_workers')->whereNotNull('worker_id')->update(['plks_printed_at' => $batchDate('completed_at')]);
    }

    public function down(): void
    {
        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->dropColumn(['cv_printed_at', 'evisa_submitted_at', 'evisa_printed_at', 'plks_printed_at']);
        });
    }
};
