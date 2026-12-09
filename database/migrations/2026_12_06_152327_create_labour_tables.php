<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Labour module: worker status history, and leave applications (home leave, with CLAB's letter for Immigration). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('worker_status_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->string('from_status')->nullable();
            $table->string('from_substatus')->nullable();
            $table->string('to_status');
            $table->string('to_substatus');
            $table->string('reason', 500);
            $table->string('changed_by');
            $table->dateTime('changed_at');
            $table->timestamps();
        });

        Schema::create('leave_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('reference_no')->nullable()->unique();
            $table->string('reason');
            $table->string('destination');
            $table->date('leave_from');
            $table->date('return_by');
            $table->string('status')->default('pending')->index(); // pending, approved, rejected, cancelled
            $table->string('applied_by');
            $table->dateTime('applied_at');
            $table->string('decided_by')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->date('returned_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_applications');
        Schema::dropIfExists('worker_status_changes');
    }
};
