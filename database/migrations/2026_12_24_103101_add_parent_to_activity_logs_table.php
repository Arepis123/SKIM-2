<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The application an entry's record is part of (ActivityLog::PARTS: an approval request, step, done mark or tracking
 * log of a batch, renewal, transfer…), kept when written, so the entry links to the application and is listed with it
 * after the part is gone. Entries already written have none.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->string('parent_type')->nullable()->after('subject_name');
            $table->unsignedBigInteger('parent_id')->nullable()->after('parent_type');
            $table->index(['parent_type', 'parent_id']);
        });
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropIndex(['parent_type', 'parent_id']);
            $table->dropColumn(['parent_type', 'parent_id']);
        });
    }
};
