<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An approval request now starts when the application is sent (in_progress while staff do their steps, so whoever
 * asked sees where it waits) and reaches the CEO at the CEO's step (reached_ceo_at: the CEO sees only those). round:
 * the round of an application with an approval chain the request belongs to. Every request so far was made at the
 * CEO's step; those applications already sent and still at a staff step are given theirs.
 *
 * Plain queries, with only the columns there are at this point, so later changes to the models never break it.
 */
return new class extends Migration
{
    /**
     * Each application with an approval chain, by subject type: its table, and its steps' table and column for it.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    private const CHAINS = [
        'vdr_batch' => ['vdr_batches', 'vdr_approval_steps', 'vdr_batch_id'],
        'permit_renewal' => ['permit_renewals', 'permit_renewal_approval_steps', 'permit_renewal_id'],
        'outsource_renewal' => ['outsource_renewals', 'outsource_renewal_approval_steps', 'outsource_renewal_id'],
        'payment_request' => ['payment_requests', 'payment_request_approval_steps', 'payment_request_id'],
    ];

    public function up(): void
    {
        Schema::table('approval_requests', function (Blueprint $table) {
            $table->unsignedInteger('round')->nullable()->after('subject_id');
            $table->dateTime('reached_ceo_at')->nullable()->after('requested_at');
        });

        DB::table('approval_requests')->update(['reached_ceo_at' => DB::raw('requested_at')]);

        // The round: the last with a step done by the time it was asked for, or the application's round now
        foreach (self::CHAINS as $type => [$table, $steps, $column]) {
            DB::table('approval_requests')->where('subject_type', $type)->update(['round' => DB::raw(
                "coalesce((select max(s.round) from {$steps} s where s.{$column} = approval_requests.subject_id and s.acted_at <= approval_requests.requested_at),
                    (select a.approval_round from {$table} a where a.id = approval_requests.subject_id))"
            )]);
        }

        // Sent, and still at a staff step before the CEO's: asked for by whoever sent it, when it was last changed
        foreach (self::CHAINS as $type => [$table]) {
            $this->start($type, DB::table($table)->where('status', 'in_approval')->where('approval_step', '!=', 'ceo_approved')->whereNotNull('sent_by_id')
                // Only these payment requests go to the CEO
                ->when($type === 'payment_request', fn ($query) => $query->where('purpose', 'lanjutan'))
                ->get(['id', 'sent_by_id as asked_by', 'updated_at as asked_at', 'approval_round as round']));
        }
        $this->start('local_transfer', DB::table('local_transfers')->where('status', 'requested')->where('approval_step', 'hou_verified')->whereNotNull('requested_by_id')
            ->get(['id', 'requested_by_id as asked_by', 'created_at as asked_at', DB::raw('null as round')]));
    }

    /**
     * The request in progress of each of these applications without an open one.
     *
     * @param  Collection<int, object>  $applications
     */
    private function start(string $type, Collection $applications): void
    {
        $open = DB::table('approval_requests')->where('subject_type', $type)->whereIn('status', ['in_progress', 'pending'])->pluck('subject_id')->flip();

        foreach ($applications->reject(fn (object $application) => $open->has($application->id)) as $application) {
            DB::table('approval_requests')->insert([
                'subject_type' => $type, 'subject_id' => $application->id, 'round' => $application->round, 'requested_by' => $application->asked_by,
                'requested_at' => $application->asked_at ?? now(), 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('approval_requests')->whereNull('reached_ceo_at')->delete();

        Schema::table('approval_requests', function (Blueprint $table) {
            $table->dropColumn(['round', 'reached_ceo_at']);
        });
    }
};
