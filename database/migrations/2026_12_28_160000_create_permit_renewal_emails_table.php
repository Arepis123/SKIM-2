<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The emails SKIM sent to PLKS renewals' contractors, as sent: who to, the message, the workers it was about and the
 * files with it (each file's name and size, and its renewal document while there is one).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permit_renewal_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('permit_renewal_id')->constrained()->cascadeOnDelete();
            $table->string('kind');
            $table->string('sent_to', 500);
            $table->string('copied_to', 500)->nullable();
            $table->string('subject');
            $table->text('message');
            $table->json('worker_ids');
            $table->json('attachments');
            $table->string('sent_by');
            $table->foreignId('sent_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_renewal_emails');
    }
};
