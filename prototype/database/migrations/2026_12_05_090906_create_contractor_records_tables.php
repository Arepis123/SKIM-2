<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Audit trail of contractor status changes.
        Schema::create('contractor_status_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('from_status')->nullable();      // null for the first status
            $table->string('to_status');
            $table->text('reason');
            $table->string('changed_by');                   // officer's name
            $table->timestamp('changed_at');
            $table->timestamps();
        });

        // Immigration special passes held by the contractor's foreign workers.
        Schema::create('special_passes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('pass_no')->unique();
            $table->string('worker_name');
            $table->string('passport_no');
            $table->string('nationality');
            $table->string('reason');
            $table->date('issued_at');
            $table->date('expires_at');
            $table->boolean('cancelled')->default(false);
            $table->timestamps();
        });

        // Supporting documents (SSM, CIDB, CLAB certificates…).
        Schema::create('contractor_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type');
            $table->string('file_name');
            $table->unsignedInteger('size');                // bytes
            $table->string('path')->nullable();             // null for prototype sample documents (no file)
            $table->string('status')->default('pending');   // verified, pending, rejected
            $table->string('uploaded_by');
            $table->timestamp('uploaded_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contractor_documents');
        Schema::dropIfExists('special_passes');
        Schema::dropIfExists('contractor_status_changes');
    }
};
