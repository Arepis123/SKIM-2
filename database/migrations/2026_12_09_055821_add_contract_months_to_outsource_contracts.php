<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An outsource contract is usually 12 months, sometimes another length (6 months, now and then). */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['local_transfers', 'vdr_batches'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->unsignedTinyInteger('contract_months')->nullable()->after('contract_no');
            });
        }
    }

    public function down(): void
    {
        foreach (['local_transfers', 'vdr_batches'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('contract_months');
            });
        }
    }
};
