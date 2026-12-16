<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marking an ended application as done, for audit (CanBeMarkedDone): who closed it off, when and their remark, on
 * the application itself, and every mark and undo in done_marks. Legacy kept the same on workorders
 * (wo_iswithdrawal), batches (batch_iswithdrawal) and local transfers (avlab_isclosed).
 */
return new class extends Migration
{
    private const TABLES = ['vdr_batches', 'permit_renewals', 'local_transfers'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dateTime('done_at')->nullable()->index();
                $table->string('done_by')->nullable();
                $table->foreignId('done_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('done_note')->nullable();
            });
        }

        Schema::create('done_marks', function (Blueprint $table) {
            $table->id();
            $table->morphs('subject');
            $table->string('action', 10); // done, undone
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('by');
            $table->string('note')->nullable(); // the remark when marked done; the reason when undone
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('done_marks');

        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('done_user_id');
                $table->dropIndex(['done_at']);
                $table->dropColumn(['done_at', 'done_by', 'done_note']);
            });
        }
    }
};
