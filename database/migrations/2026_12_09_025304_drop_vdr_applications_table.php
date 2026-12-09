<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The Management dashboard's placeholder VDR applications: replaced by VDR batches. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('vdr_applications');
    }

    public function down(): void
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
    }
};
