<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A batch's person in charge is whoever processes it: set when the Operation Assistant ticks "Mark as processed", so
 * empty until then. The attending officer is whoever registered it at the counter: the account that keyed it in.
 * Batches already registered follow suit: the person in charge becomes whoever last processed the batch (none if no
 * one has yet), and a batch without an attending officer gets whoever registered it, from its log.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->string('person_in_charge')->nullable()->change();
        });

        DB::table('vdr_batches')->update(['person_in_charge' => null]);
        DB::table('vdr_approval_steps')->where('step', 'processed')->where('outcome', 'done')
            ->orderBy('acted_at')->orderBy('id')
            ->each(fn (object $step) => DB::table('vdr_batches')->where('id', $step->vdr_batch_id)->update(['person_in_charge' => $step->by_name]));

        DB::table('vdr_logs')->whereNotNull('vdr_batch_id')->where('kind', 'event')->where('remarks', 'like', 'Batch registered%')
            ->orderBy('logged_at')->orderBy('id')
            ->each(fn (object $log) => DB::table('vdr_batches')->where('id', $log->vdr_batch_id)->whereNull('attending_officer')->update(['attending_officer' => $log->attend_by]));
    }

    public function down(): void
    {
        DB::table('vdr_batches')->whereNull('person_in_charge')->update(['person_in_charge' => DB::raw("COALESCE(attending_officer, '')")]);

        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->string('person_in_charge')->nullable(false)->change();
        });
    }
};
