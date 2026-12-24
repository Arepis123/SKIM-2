<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A local transfer's tracking log and documents, as a VDR batch keeps them: staff remarks and notes to follow up
 * (marked done with the action taken), SKIM's note of each upload and deletion, and the files uploaded on the transfer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('local_transfer_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('local_transfer_id')->constrained()->cascadeOnDelete();
            $table->string('kind'); // event, remark, note
            $table->dateTime('logged_at');
            $table->string('attend_by');
            $table->text('remarks');
            $table->text('action')->nullable();
            $table->string('action_by')->nullable();
            $table->date('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('local_transfer_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('local_transfer_id')->constrained()->cascadeOnDelete();
            $table->string('file_name');                    // as uploaded, e.g. Surat_Pelepasan.pdf
            $table->string('description')->nullable();      // what it is, e.g. "Release letter"
            $table->unsignedInteger('size');                // bytes
            $table->string('path')->nullable();             // null for a document on record without its file
            $table->string('uploaded_by');
            $table->dateTime('uploaded_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_transfer_documents');
        Schema::dropIfExists('local_transfer_logs');
    }
};
