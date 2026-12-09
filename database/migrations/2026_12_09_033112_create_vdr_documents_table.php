<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Documents kept on a VDR workorder or one of its batches (the legacy "List of workorder / batch documents"),
     * and the workorder's basic required documents, ticked off with the date each was received.
     */
    public function up(): void
    {
        Schema::create('vdr_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vdr_workorder_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vdr_batch_id')->nullable()->constrained()->cascadeOnDelete(); // null: the workorder's own
            $table->string('file_name');                    // as uploaded, e.g. Evisa-Note-BATCH_2.pdf
            $table->string('description')->nullable();      // what it is, e.g. "E-visa note"
            $table->unsignedInteger('size');                // bytes
            $table->string('path')->nullable();             // null for prototype sample documents (no file)
            $table->string('uploaded_by');
            $table->dateTime('uploaded_at');
            $table->timestamps();
        });

        Schema::table('vdr_workorders', function (Blueprint $table) {
            // VdrWorkorder::REQUIRED_DOCUMENTS key => {on: date received, by: who ticked it}
            $table->json('documents_received')->nullable()->after('created_by');
        });
    }

    public function down(): void
    {
        Schema::table('vdr_workorders', function (Blueprint $table) {
            $table->dropColumn('documents_received');
        });
        Schema::dropIfExists('vdr_documents');
    }
};
