<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Operation issue payment advices too, in Renewal and VDR: for a PLKS renewal or a VDR batch (subject), or before there
 * is one. A renewal's advice keeps the workers it is for, who are in Labour already.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_advices', function (Blueprint $table) {
            $table->string('module', 20)->default('finance')->after('payment_type');   // where it was issued: finance, renewal or vdr
            $table->nullableMorphs('subject');                                         // the PLKS renewal or VDR batch it is for
        });

        Schema::create('payment_advice_worker', function (Blueprint $table) {
            $table->foreignId('payment_advice_id')->constrained('payment_advices')->cascadeOnDelete();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();

            $table->primary(['payment_advice_id', 'worker_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_advice_worker');
        Schema::table('payment_advices', function (Blueprint $table) {
            $table->dropMorphs('subject');
            $table->dropColumn('module');
        });
    }
};
