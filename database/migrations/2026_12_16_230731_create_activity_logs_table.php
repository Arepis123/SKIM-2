<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who did what in SKIM, from now on (Super Admin > Activity Logs): each add, change and delete of a record, with
     * what changed, and each export and download. Kept two years (ActivityLog::KEEP_YEARS).
     */
    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // null: SKIM itself, or not signed in
            $table->string('user_name', 100);       // as it was then
            $table->string('action', 20);           // ActivityLog::ACTIONS
            $table->string('subject_type')->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_name')->nullable(); // the record as it was named then
            $table->string('description')->nullable();  // what was exported or downloaded
            $table->json('fields')->nullable();         // field => [from, to]
            $table->string('ip_address', 45)->nullable();
            $table->dateTime('occurred_at');
            $table->index(['user_id', 'occurred_at']);
            $table->index(['subject_type', 'subject_id']);
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
    }
};
