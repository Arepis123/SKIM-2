<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A new worker's first work permit and green card, the legacy "First Year Renewal": when their papers went to
 * Immigration (JIM), plks_printed_at being when they came back, when their CIDB green card was processed, on which
 * proforma invoice, and when it was received. Or since when no green card will come, and why.
 *
 * Until now SKIM took the handover for the day they went to JIM, so those with their PLKS keep that date. The others are
 * to be submitted. An open batch with a worker who has theirs stands at the stage that worker now waits at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->date('jim_submitted_at')->nullable()->after('handed_over_at');
            $table->date('green_card_processed_at')->nullable()->after('no_plks_reason');
            $table->string('proforma_invoice')->nullable()->after('green_card_processed_at');
            $table->date('green_card_received_at')->nullable()->after('proforma_invoice');
            $table->date('no_green_card_at')->nullable()->after('green_card_received_at');
            $table->string('no_green_card_reason')->nullable()->after('no_green_card_at');
        });

        DB::table('vdr_batch_workers')->whereNotNull('plks_printed_at')->update(['jim_submitted_at' => DB::raw('handed_over_at')]);
        DB::table('vdr_batches')->where('status', 'handed_over')->whereExists(fn (Builder $query) => $query->from('vdr_batch_workers')
            ->whereColumn('vdr_batch_workers.vdr_batch_id', 'vdr_batches.id')->whereNotNull('vdr_batch_workers.plks_printed_at'))->update(['status' => 'jim_received']);
    }

    public function down(): void
    {
        DB::table('vdr_batches')->whereIn('status', ['jim_submitted', 'jim_received'])->update(['status' => 'handed_over']);
        Schema::table('vdr_batch_workers', fn (Blueprint $table) => $table->dropColumn([
            'jim_submitted_at', 'green_card_processed_at', 'proforma_invoice', 'green_card_received_at', 'no_green_card_at', 'no_green_card_reason',
        ]));
    }
};
