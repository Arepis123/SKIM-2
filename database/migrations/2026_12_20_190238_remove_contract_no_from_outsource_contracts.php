<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CLAB's outsource contracts have no number, in the legacy system either: a contract is known by its transfer,
 * VDR batch or renewal, its contractor and its dates.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['local_transfers', 'vdr_batches'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropUnique(['contract_no']);
                $table->dropColumn('contract_no');
            });
        }

        Schema::table('worker_contracts', function (Blueprint $table) {
            $table->dropIndex(['contract_no']);
            $table->dropColumn('contract_no');
        });
    }

    /**
     * Reverse the migrations. The numbers given before are not brought back.
     */
    public function down(): void
    {
        foreach (['local_transfers', 'vdr_batches'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->string('contract_no')->nullable()->unique();
            });
        }

        Schema::table('worker_contracts', function (Blueprint $table) {
            $table->string('contract_no')->nullable()->index()->after('id');
        });
    }
};
