<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each outsourced worker's contract with a contractor: the legacy contract_worker table, which e-Salary reads to know
 * whose salary each contractor pays. One row per worker per contract (period, start, end, and the date it ended
 * early, con_end_new). Kept from the legacy table: contractor, worker, period, dates, who made it. Added: the
 * contract no. it was printed under, the local transfer or VDR batch that made it, and why it ended early. The
 * worker's passport no. and entry date are not copied: they are read from the worker, so they are always current.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('worker_contracts', function (Blueprint $table) {
            $table->id();
            $table->string('contract_no')->index();
            $table->foreignId('contractor_id')->constrained();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->foreignId('local_transfer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('vdr_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('period_months');
            $table->date('starts_at');
            $table->date('ends_at')->index();
            $table->date('ended_at')->nullable();
            $table->string('end_reason')->nullable();
            $table->string('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_contracts');
    }
};
