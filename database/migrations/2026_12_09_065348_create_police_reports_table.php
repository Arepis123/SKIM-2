<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Police reports CLAB lodges for workers it can't trace (usually two months after their permit expired). One report
 * names many workers: its file is kept once here, and each worker named in it has a document linking to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('police_reports', function (Blueprint $table) {
            $table->id();
            $table->string('report_no')->index();
            $table->string('police_station')->nullable();
            $table->date('reported_on');
            $table->string('file_name');                   // stored as, e.g. POLICE-REPORT-IPD-KL-12345-2026.pdf
            $table->string('original_name')->nullable();   // as uploaded
            $table->unsignedInteger('size');
            $table->string('path')->nullable();
            $table->string('uploaded_by');
            $table->timestamps();
        });

        Schema::table('worker_documents', function (Blueprint $table) {
            $table->foreignId('police_report_id')->nullable()->after('worker_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('worker_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('police_report_id');
        });
        Schema::dropIfExists('police_reports');
    }
};
