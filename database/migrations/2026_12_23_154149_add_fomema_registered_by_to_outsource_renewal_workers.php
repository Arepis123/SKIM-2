<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who registered the worker on FOMEMA: the start of FOMEMA, the first step CLAB tracks on the renewal (the user, 23 Dec
     * 2026). fomema_by is whoever keyed in FOMEMA last, so workers registered before now take it, the nearest there is.
     */
    public function up(): void
    {
        Schema::table('outsource_renewal_workers', function (Blueprint $table) {
            $table->string('fomema_registered_by')->nullable()->after('fomema_registered_at');
        });

        DB::table('outsource_renewal_workers')->whereNotNull('fomema_registered_at')->update(['fomema_registered_by' => DB::raw('fomema_by')]);
    }

    public function down(): void
    {
        Schema::table('outsource_renewal_workers', function (Blueprint $table) {
            $table->dropColumn('fomema_registered_by');
        });
    }
};
