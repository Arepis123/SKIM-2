<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Why FOMEMA found the worker unfit, keyed in with the result (the user, 23 Dec 2026). */
    public function up(): void
    {
        Schema::table('outsource_renewal_workers', function (Blueprint $table) {
            $table->string('fomema_unfit_reason')->nullable()->after('fomema_result_at');
        });
    }

    public function down(): void
    {
        Schema::table('outsource_renewal_workers', function (Blueprint $table) {
            $table->dropColumn('fomema_unfit_reason');
        });
    }
};
