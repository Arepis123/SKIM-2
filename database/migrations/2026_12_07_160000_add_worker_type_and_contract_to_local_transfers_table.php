<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A transfer moves either Normal workers (the contractor's own, for good) or Outsource workers (CLAB's):
 * CLAB places those with the receiving contractor on a one-year contract, and they must come back to CLAB
 * when it ends. Staff generate the contract after Management approve, before the handover.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_transfers', function (Blueprint $table) {
            $table->string('worker_type')->default('normal')->after('workers_count');
            $table->string('contract_no')->nullable()->unique();
            $table->date('contract_starts_at')->nullable();
            $table->date('contract_ends_at')->nullable()->index();
            $table->timestamp('contract_generated_at')->nullable();
            $table->string('contract_generated_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('local_transfers', function (Blueprint $table) {
            $table->dropUnique(['contract_no']);
            $table->dropIndex(['contract_ends_at']);
            $table->dropColumn(['worker_type', 'contract_no', 'contract_starts_at', 'contract_ends_at', 'contract_generated_at', 'contract_generated_by']);
        });
    }
};
