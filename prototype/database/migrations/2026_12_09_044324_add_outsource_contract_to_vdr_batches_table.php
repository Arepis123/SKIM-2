<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An outsource batch's workers go to the contractor on CLAB's one-year contract, as in an outsource local transfer:
 * staff generate it once the workers arrive, before the handover; the year runs from the handover date, and the
 * workers must be back with CLAB when it ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->string('contract_no')->nullable()->unique();
            $table->date('contract_starts_at')->nullable();
            $table->date('contract_ends_at')->nullable()->index();
            $table->timestamp('contract_generated_at')->nullable();
            $table->string('contract_generated_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->dropUnique(['contract_no']);
            $table->dropIndex(['contract_ends_at']);
            $table->dropColumn(['contract_no', 'contract_starts_at', 'contract_ends_at', 'contract_generated_at', 'contract_generated_by']);
        });
    }
};
