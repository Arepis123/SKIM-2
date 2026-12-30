<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Green cards replaced outside a renewal, one a worker: lost, or for a new passport (the user, 30 Dec 2026). The money to
 * pay CIDB is asked for on a payment request like a renewal's green card, so a worker on one can be in either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('green_card_replacements', function (Blueprint $table) {
            $table->id();
            $table->string('workorder_no')->unique(); // "100391/12/26", one running number with VDR workorders and renewals
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('worker_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('passport_no')->default('');
            $table->string('nationality')->nullable();
            $table->string('reason'); // lost, new_passport
            $table->string('stage')->default('open')->index(); // open, gc_processed, completed, cancelled
            $table->date('opened_at');
            $table->string('created_by');
            $table->string('contractor_payment_ref')->nullable(); // what the contractor paid CLAB: a lost card's comes first
            $table->string('note')->nullable();
            $table->date('gc_processed_at')->nullable();
            $table->string('gc_processed_by')->nullable();
            $table->string('proforma_invoice')->nullable()->index();
            $table->date('tp_received_at')->nullable();
            $table->string('tp_received_by')->nullable();
            $table->date('green_card_expires_at')->nullable(); // on the TP
            $table->date('cancelled_at')->nullable();
            $table->string('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();
        });

        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->foreignId('green_card_replacement_id')->nullable()->after('permit_renewal_worker_id')->constrained()->cascadeOnDelete();

            $table->unique(['payment_request_id', 'green_card_replacement_id'], 'payment_request_replacements_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->dropForeign(['green_card_replacement_id']);
            $table->dropUnique('payment_request_replacements_unique');
            $table->dropColumn('green_card_replacement_id');
        });

        Schema::dropIfExists('green_card_replacements');
    }
};
