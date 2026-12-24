<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who sent an application with an approval chain for approval (HasApprovalChain::sendForApproval), so that the CEO's
 * approval request is asked for by them, not by whoever did the step before the CEO's. Filled in for what is there
 * from each application's tracking log ("Sent for approval."), as are the requests already made.
 */
return new class extends Migration
{
    /**
     * Each application with an approval chain: its table, its approval request's subject type, its tracking log, the
     * log's column for it, and what its log entries start with.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    private const CHAINS = [
        'vdr_batches' => ['vdr_batch', 'vdr_logs', 'vdr_batch_id', ''],
        'permit_renewals' => ['permit_renewal', 'permit_renewal_logs', 'permit_renewal_id', ''],
        'outsource_renewals' => ['outsource_renewal', 'outsource_renewal_logs', 'outsource_renewal_id', ''],
        'payment_requests' => ['payment_request', 'outsource_renewal_logs', 'outsource_renewal_id', 'Payment request '],
    ];

    public function up(): void
    {
        foreach (array_keys(self::CHAINS) as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->foreignId('sent_by_id')->nullable()->after('approval_round')->constrained('users')->nullOnDelete();
            });
        }

        $users = DB::table('users')->pluck('id', 'name');

        foreach (self::CHAINS as $table => [$type, $logs, $column, $prefix]) {
            foreach (DB::table($table)->where('approval_round', '>', 0)->get() as $application) {
                $logId = $prefix ? $application->outsource_renewal_id : $application->id;
                $remarks = $prefix ? "{$prefix}{$application->reference_no}: Sent for approval%" : 'Sent for approval%';
                $sends = DB::table($logs)->where($column, $logId)->where('remarks', 'like', $remarks)
                    ->orderByDesc('logged_at')->orderByDesc('id')->get(['logged_at', 'attend_by']);

                $sender = $users[$sends->first()?->attend_by] ?? null;
                if ($sender) {
                    DB::table($table)->where('id', $application->id)->update(['sent_by_id' => $sender]);
                }

                // Each request was asked for by whoever sent that round
                $requests = DB::table('approval_requests')->where('subject_type', $type)->where('subject_id', $application->id)->get(['id', 'requested_at']);
                foreach ($requests as $request) {
                    $send = $sends->first(fn (object $send) => $send->logged_at <= $request->requested_at);
                    if (isset($users[$send?->attend_by])) {
                        DB::table('approval_requests')->where('id', $request->id)->update(['requested_by' => $users[$send->attend_by]]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::CHAINS) as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropConstrainedForeignId('sent_by_id');
            });
        }
    }
};
