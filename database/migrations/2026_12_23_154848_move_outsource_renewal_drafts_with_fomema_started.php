<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** A draft with a worker registered on FOMEMA is at the new FOMEMA started stage (the user, 23 Dec 2026). */
    public function up(): void
    {
        DB::table('outsource_renewals')->where('status', 'draft')
            ->whereExists(fn ($query) => $query->select(DB::raw(1))->from('outsource_renewal_workers')
                ->whereColumn('outsource_renewal_workers.outsource_renewal_id', 'outsource_renewals.id')
                ->whereNotNull('outsource_renewal_workers.fomema_registered_at'))
            ->update(['status' => 'fomema']);
    }

    public function down(): void
    {
        DB::table('outsource_renewals')->where('status', 'fomema')->update(['status' => 'draft']);
    }
};
