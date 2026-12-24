<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each round of an application's approval, step by step, as it was sent: the steps of its kind (approval_flow_steps)
 * copied when it is sent, each keeping its setup step (approval_flow_step_id) so its approver is read live, with the
 * step's name then, when it was reached, and how it was decided, by whom, for whom and in what capacity. Keyed by the
 * application and round, so history can be kept with no approval request (approval_request_id null), as the legacy
 * import will need. Names are kept as written, so renaming a user or a step changes no past decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_request_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_request_id')->nullable()->constrained()->nullOnDelete();
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->unsignedSmallInteger('round')->default(1);
            $table->foreignId('approval_flow_step_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('sort');
            $table->string('name', 120);
            $table->dateTime('reached_at')->nullable();
            $table->string('outcome', 20)->nullable(); // approved, rejected (returned with Draft)
            $table->foreignId('decided_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decided_by_name', 100)->nullable();
            $table->foreignId('on_behalf_of_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('on_behalf_of_name', 100)->nullable();
            $table->string('capacity', 20)->nullable(); // approver, stand_in, super_admin
            $table->string('note', 500)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id', 'round']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_request_steps');
    }
};
