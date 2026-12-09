<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CLAB's three worker operations, kept at application level (a group of workers per application).
 * VDR: bringing new workers in (visa and permit). Renewal: renewing work permits. Local transfer:
 * moving workers between CLAB contractors. The dashboard reads these; the modules will build on them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vdr_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('reference_no')->unique();
            $table->unsignedInteger('workers_count');
            $table->string('nationality');
            $table->string('status')->index();
            $table->date('submitted_at')->index();
            $table->date('completed_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('permit_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('reference_no')->unique();
            $table->unsignedInteger('workers_count');
            $table->string('status')->index();
            $table->date('submitted_at')->index();
            $table->date('completed_at')->nullable()->index();
            $table->timestamps();
        });

        Schema::create('local_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_contractor_id')->constrained('contractors')->cascadeOnDelete();
            $table->foreignId('to_contractor_id')->constrained('contractors')->cascadeOnDelete();
            $table->string('reference_no')->unique();
            $table->unsignedInteger('workers_count');
            $table->string('status')->index();
            $table->date('submitted_at')->index();
            $table->date('completed_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_transfers');
        Schema::dropIfExists('permit_renewals');
        Schema::dropIfExists('vdr_applications');
    }
};
