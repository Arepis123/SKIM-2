<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A local transfer's approval: HOU Operation verify it, then the CEO approves it (LocalTransfer::APPROVAL_STEPS).
 * approval_step is the step waiting while it is requested; hou_* is what HOU Operation did; requested_by_id is who
 * asked, as the request to the CEO is now sent only once HOU Operation have verified it.
 *
 * Transfers asked for before: whoever sent the request asked for it, and one still waiting is waiting for the CEO.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_transfers', function (Blueprint $table) {
            $table->foreignId('requested_by_id')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->string('approval_step', 20)->nullable()->after('requested_by_id');
            $table->string('hou_outcome', 10)->nullable()->after('approval_step');
            $table->foreignId('hou_user_id')->nullable()->after('hou_outcome')->constrained('users')->nullOnDelete();
            $table->string('hou_by')->nullable()->after('hou_user_id');
            $table->timestamp('hou_at')->nullable()->after('hou_by');
            $table->text('hou_note')->nullable()->after('hou_at');
        });

        $requests = DB::table('approval_requests')->where('subject_type', 'local_transfer')
            ->orderBy('id')->get(['subject_id', 'requested_by', 'status']);

        foreach ($requests->groupBy('subject_id') as $transferId => $forTransfer) {
            DB::table('local_transfers')->where('id', $transferId)->update(['requested_by_id' => $forTransfer->first()->requested_by]);
        }

        $waitingForCeo = $requests->where('status', 'pending')->pluck('subject_id')->all();
        DB::table('local_transfers')->where('status', 'requested')->whereIn('id', $waitingForCeo)->update(['approval_step' => 'ceo_approved']);
        DB::table('local_transfers')->where('status', 'requested')->whereNotIn('id', $waitingForCeo)->update(['approval_step' => 'hou_verified']);
    }

    public function down(): void
    {
        Schema::table('local_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requested_by_id');
            $table->dropConstrainedForeignId('hou_user_id');
            $table->dropColumn(['approval_step', 'hou_outcome', 'hou_by', 'hou_at', 'hou_note']);
        });
    }
};
