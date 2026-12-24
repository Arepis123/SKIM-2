<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A worker's document put on their record from a renewal's documents: it shares that document's file. Null once the
 * renewal's document is deleted; the worker's stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('worker_documents', function (Blueprint $table) {
            $table->foreignId('renewal_document_id')->nullable()->after('police_report_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('worker_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('renewal_document_id');
        });
    }
};
