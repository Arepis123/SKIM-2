<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The periods an approver is away and who stands in for them (Settings > Away, Configuration > Stand-Ins): from
 * starts_on to ends_on, both included, both may decide the approver's steps. Kept for good, with the names as they were
 * then: ended before its last day, it has ended_at. opened_at and closed_at: when the stand-in was told what waits,
 * and when what they were told of was closed again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_delegations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approver_id')->constrained('users')->restrictOnDelete();
            $table->string('approver_name', 100);
            $table->foreignId('stand_in_id')->constrained('users')->restrictOnDelete();
            $table->string('stand_in_name', 100);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason', 255);
            $table->foreignId('set_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('set_by_name', 100);
            $table->dateTime('ended_at')->nullable();
            $table->foreignId('ended_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ended_by_name', 100)->nullable();
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();

            $table->index(['approver_id', 'ends_on']);
            $table->index(['stand_in_id', 'ends_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_delegations');
    }
};
