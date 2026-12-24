<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuration › Approval Steps: each kind of application's approval steps (approval_flows, one row per kind, with
 * its Reject switch), in order, each with the one user who approves it (approval_flow_steps; a step in use is retired,
 * never deleted, and legacy_key is the step's key in SKIM's chains before, for moving applications over and the
 * legacy import), and every change of a step's approver, with the names as they were (approval_flow_step_changes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_flows', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40)->unique(); // ApprovalFlow::TYPES
            $table->boolean('can_reject')->default(false);
            $table->timestamps();
        });

        Schema::create('approval_flow_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_flow_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('sort');
            $table->string('name', 120);
            $table->string('legacy_key', 40)->nullable();
            $table->foreignId('approver_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('retired_at')->nullable();
            $table->foreignId('retired_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['approval_flow_id', 'sort']);
        });

        Schema::create('approval_flow_step_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_flow_step_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('from_name', 100)->nullable();
            $table->foreignId('to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('to_name', 100)->nullable();
            $table->foreignId('changed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('changed_by_name', 100);
            $table->string('note')->nullable();
            $table->dateTime('changed_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_flow_step_changes');
        Schema::dropIfExists('approval_flow_steps');
        Schema::dropIfExists('approval_flows');
    }
};
