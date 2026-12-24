<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Received and Processed are statuses ticked on a VDR batch before its approval, no longer steps of it: who ticked each
 * and when, by name as it was then. sent_back_*: a received batch sent back to its draft before it was processed, and
 * why, until it is received again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->dateTime('received_at')->nullable()->after('sent_by_id');
            $table->foreignId('received_by_id')->nullable()->after('received_at')->constrained('users')->nullOnDelete();
            $table->string('received_by')->nullable()->after('received_by_id');
            $table->dateTime('processed_at')->nullable()->after('received_by');
            $table->foreignId('processed_by_id')->nullable()->after('processed_at')->constrained('users')->nullOnDelete();
            $table->string('processed_by')->nullable()->after('processed_by_id');
            $table->dateTime('sent_back_at')->nullable()->after('processed_by');
            $table->string('sent_back_by')->nullable()->after('sent_back_at');
            $table->string('sent_back_reason', 500)->nullable()->after('sent_back_by');
        });
    }

    public function down(): void
    {
        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('received_by_id');
            $table->dropConstrainedForeignId('processed_by_id');
            $table->dropColumn(['received_at', 'received_by', 'processed_at', 'processed_by', 'sent_back_at', 'sent_back_by', 'sent_back_reason']);
        });
    }
};
