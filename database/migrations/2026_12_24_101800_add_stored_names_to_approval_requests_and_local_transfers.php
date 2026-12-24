<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who asked for an approval and who decided it, by name as it was then (approval_requests.requested_by_name and
 * decided_by_name, local_transfers.requested_by_name), so renaming them later never rewrites a past request. Requests
 * already decided take the name SKIM kept at the time where it has one: the decider's step in the request's round (a
 * VDR batch, renewal or payment request), the leave's decided_by, HOU Operation's hou_by on a transfer they rejected;
 * otherwise, as for every requester, the user's name now. DB queries only, so later changes to the models never break
 * this migration; on a new database there is nothing to fill in.
 */
return new class extends Migration
{
    /**
     * Each application with an approval chain, by subject type: its steps' table and its column there.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const STEPS = [
        'vdr_batch' => ['vdr_approval_steps', 'vdr_batch_id'],
        'permit_renewal' => ['permit_renewal_approval_steps', 'permit_renewal_id'],
        'outsource_renewal' => ['outsource_renewal_approval_steps', 'outsource_renewal_id'],
        'payment_request' => ['payment_request_approval_steps', 'payment_request_id'],
    ];

    public function up(): void
    {
        Schema::table('approval_requests', function (Blueprint $table) {
            $table->string('requested_by_name')->nullable()->after('requested_by');
            $table->string('decided_by_name')->nullable()->after('decided_by');
        });

        Schema::table('local_transfers', function (Blueprint $table) {
            $table->string('requested_by_name')->nullable()->after('requested_by_id');
        });

        DB::table('approval_requests')->whereNotNull('requested_by')->update(['requested_by_name' => DB::raw(
            '(select u.name from users u where u.id = approval_requests.requested_by)'
        )]);
        DB::table('local_transfers')->whereNotNull('requested_by_id')->update(['requested_by_name' => DB::raw(
            '(select u.name from users u where u.id = local_transfers.requested_by_id)'
        )]);

        $undecided = fn () => DB::table('approval_requests')->whereNotNull('decided_by')->whereNull('decided_by_name');

        // The CEO's step, or the step returned at, by the same person, in the request's round
        foreach (self::STEPS as $type => [$steps, $column]) {
            $undecided()->where('subject_type', $type)->update(['decided_by_name' => DB::raw(
                "(select s.by_name from {$steps} s where s.{$column} = approval_requests.subject_id and s.round = approval_requests.round
                    and s.user_id = approval_requests.decided_by order by s.id desc limit 1)"
            )]);
        }

        // Leave keeps the decider's name, unless it was cancelled since (it then holds who cancelled it)
        $undecided()->where('subject_type', 'leave')->update(['decided_by_name' => DB::raw(
            '(select l.decided_by from leave_applications l where l.id = approval_requests.subject_id and l.status = approval_requests.status)'
        )]);

        // A transfer HOU Operation rejected before it reached the CEO
        $undecided()->where('subject_type', 'local_transfer')->whereNull('reached_ceo_at')->update(['decided_by_name' => DB::raw(
            '(select t.hou_by from local_transfers t where t.id = approval_requests.subject_id and t.hou_user_id = approval_requests.decided_by)'
        )]);

        // The rest (special passes, the CEO's transfer decisions, anything not matched above): the name now
        $undecided()->update(['decided_by_name' => DB::raw('(select u.name from users u where u.id = approval_requests.decided_by)')]);
    }

    public function down(): void
    {
        Schema::table('local_transfers', function (Blueprint $table) {
            $table->dropColumn('requested_by_name');
        });

        Schema::table('approval_requests', function (Blueprint $table) {
            $table->dropColumn(['requested_by_name', 'decided_by_name']);
        });
    }
};
