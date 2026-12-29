<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** For a payer who isn't a CLAB contractor, so has no record here: their TIN and ROC go on the receipt with their name (28 Dec 2026). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->string('payer_tin', 30)->nullable()->after('received_from');  // income tax number
            $table->string('payer_roc', 30)->nullable()->after('payer_tin');      // company registration number
        });
    }

    public function down(): void
    {
        Schema::table('receipts', function (Blueprint $table) {
            $table->dropColumn(['payer_tin', 'payer_roc']);
        });
    }
};
