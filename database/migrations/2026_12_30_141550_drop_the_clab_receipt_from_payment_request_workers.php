<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contractors pay for FOMEMA in the e-CLAB portal, whether they then renew at the counter or in e-CLAB (the user, 30 Dec
 * 2026). So a worker on a PLKS FOMEMA request keeps only the ref. no. of that payment, never a CLAB receipt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('receipt_id');
            $table->dropIndex(['eclab_receipt_no']);
            $table->renameColumn('eclab_receipt_no', 'eclab_payment_ref');
        });

        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->index('eclab_payment_ref');
        });
    }

    public function down(): void
    {
        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->dropIndex(['eclab_payment_ref']);
            $table->renameColumn('eclab_payment_ref', 'eclab_receipt_no');
            $table->foreignId('receipt_id')->nullable()->after('contractor_id')->constrained()->nullOnDelete();
        });

        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->index('eclab_receipt_no');
        });
    }
};
