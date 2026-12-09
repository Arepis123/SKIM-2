<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Membership renewal emails sent to contractors from SKIM. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('sent_to');
            $table->string('sent_by');
            $table->timestamp('sent_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_reminders');
    }
};
