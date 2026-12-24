<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A worker's past passports and work permits (PLKS), each kept when a new one replaces it (Worker::booted), as legacy
 * keeps them in wkr_history, wkr_pass_history and wkr_permitexp_history. Replaced on, by and how may be unknown for
 * what is imported from legacy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('worker_past_passports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->string('passport_no')->index();
            $table->string('issue_place')->nullable();
            $table->date('expires_at')->nullable();
            $table->date('replaced_on')->nullable();
            $table->string('replaced_by')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('worker_past_permits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->string('permit_no')->nullable();
            $table->date('expires_at')->nullable();
            $table->date('replaced_on')->nullable();
            $table->string('replaced_by')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_past_permits');
        Schema::dropIfExists('worker_past_passports');
    }
};
