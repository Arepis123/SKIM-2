<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A renewal's person in charge is whoever processes it: set when Operation tick "Mark as processed", so empty until
 * then. The attending officer is whoever opened the application at the counter: the account that keyed it in.
 * Renewals already keyed in follow suit: the person in charge becomes whoever last processed the renewal (none if
 * no one has yet), and a counter renewal without an attending officer gets whoever keyed it in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permit_renewals', function (Blueprint $table) {
            $table->string('person_in_charge')->nullable()->change();
        });

        DB::table('permit_renewals')->update(['person_in_charge' => null]);
        DB::table('permit_renewal_approval_steps')->where('step', 'processed')->where('outcome', 'done')
            ->orderBy('acted_at')->orderBy('id')
            ->each(fn (object $step) => DB::table('permit_renewals')->where('id', $step->permit_renewal_id)->update(['person_in_charge' => $step->by_name]));

        DB::table('permit_renewals')->whereNull('eclab_no')->whereNull('attending_officer')->update(['attending_officer' => DB::raw('created_by')]);
    }

    public function down(): void
    {
        DB::table('permit_renewals')->whereNull('person_in_charge')->update(['person_in_charge' => DB::raw("COALESCE(created_by, '')")]);

        Schema::table('permit_renewals', function (Blueprint $table) {
            $table->string('person_in_charge')->nullable(false)->change();
        });
    }
};
