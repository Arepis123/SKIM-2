<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Documents uploaded to a renewal, PLKS or outsource (its Documents tab), as kept: each on one of them. One that is
 * also for some of its workers is on their records too (worker_documents.renewal_document_id), sharing its file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('renewal_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('permit_renewal_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('outsource_renewal_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('file_name');
            $table->string('description')->nullable();
            $table->unsignedBigInteger('size');
            $table->string('path')->nullable();
            $table->string('uploaded_by');
            $table->foreignId('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('uploaded_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('renewal_documents');
    }
};
