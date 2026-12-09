<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Local Transfer module: which workers each transfer moves, why, and how it ended (carried out by
 * a staff member, or cancelled before it was). Requests and Management's decisions stay on approval_requests.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_transfers', function (Blueprint $table) {
            $table->text('reason')->nullable()->after('workers_count');
            $table->string('completed_by')->nullable()->after('completed_at');
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
        });

        Schema::create('local_transfer_worker', function (Blueprint $table) {
            $table->id();
            $table->foreignId('local_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->unique(['local_transfer_id', 'worker_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_transfer_worker');

        Schema::table('local_transfers', function (Blueprint $table) {
            $table->dropColumn(['reason', 'completed_by', 'cancelled_at', 'cancelled_by', 'cancel_reason']);
        });
    }
};
