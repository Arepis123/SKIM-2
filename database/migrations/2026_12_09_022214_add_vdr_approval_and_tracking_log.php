<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VDR approval chain and tracking log. A staff member's position says which approval step is theirs.
 * A batch goes through the steps in rounds: when a step sends it back to Operation, the next time it is sent
 * for approval is a new round, starting again at the first step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('position')->nullable()->after('role'); // operation, operation_assistant, hou_operation, finance
        });

        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->string('approval_step')->nullable()->after('status'); // the step waiting, while in approval
            $table->unsignedInteger('approval_round')->default(0)->after('approval_step');
        });

        Schema::create('vdr_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vdr_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('round');
            $table->string('step');
            $table->string('outcome'); // done, returned
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('by_name');
            $table->text('comment')->nullable();
            $table->dateTime('acted_at');
            $table->timestamps();
        });

        // What happened to a workorder or batch (events), and notes to follow up, marked done when acted on
        Schema::create('vdr_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vdr_workorder_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vdr_batch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind'); // event, note
            $table->dateTime('logged_at');
            $table->string('attend_by');
            $table->text('remarks');
            $table->text('action')->nullable();
            $table->string('action_by')->nullable();
            $table->date('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vdr_logs');
        Schema::dropIfExists('vdr_approval_steps');
        Schema::table('vdr_batches', fn (Blueprint $table) => $table->dropColumn(['approval_step', 'approval_round']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('position'));
    }
};
