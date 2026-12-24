<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A contractor asked whether a worker who is Runaway in SKIM is still with them, when told their renewed workers'
 * ePass is ready (App\Models\RunawayCheck), and their answer once it comes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('runaway_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('permit_renewal_id')->nullable()->constrained()->nullOnDelete();
            $table->date('asked_on');
            $table->string('asked_by');
            $table->string('answer', 20)->nullable();
            $table->date('answered_on')->nullable();
            $table->string('answered_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('runaway_checks');
    }
};
