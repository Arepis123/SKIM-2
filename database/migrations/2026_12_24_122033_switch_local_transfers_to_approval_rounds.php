<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Local transfers move to the approval setup (Configuration > Approval Steps): their two steps' approvers are those who
 * do them as of now, HOU Operation's and the CEO, and every transfer sent for approval gets its round of steps, from
 * what HOU Operation did (hou_*) and its request to the CEO.
 *
 * One waiting for HOU Operation waits at the first step, whose approver is told; one waiting for the CEO at the second,
 * with the first done. One asked for before HOU Operation had a step (15 Dec 2026) has the CEO's step only. One rejected
 * by HOU Operation before requests started there gets its request, rejected at the first step. One still waiting whose
 * requester isn't known becomes a draft, for staff to send again. Transfers with no approval on record stay without.
 *
 * Plain queries, so later changes to the models can't change what this does; it skips what is done already, so it can
 * run again.
 */
return new class extends Migration
{
    private const TYPE = 'local_transfer';

    public function up(): void
    {
        $now = now();
        $setup = $this->setup($now);
        $roles = DB::table('users')->pluck('role', 'id');
        $done = DB::table('approval_request_steps')->where('subject_type', self::TYPE)->whereNotNull('approval_request_id')->distinct()->pluck('approval_request_id')->flip();

        DB::table('local_transfers')->chunkById(500, function (Collection $transfers) use ($now, $setup, $roles, $done) {
            $requests = DB::table('approval_requests')->where('subject_type', self::TYPE)->whereIn('subject_id', $transfers->pluck('id'))->orderBy('id')->get()->groupBy('subject_id');

            foreach ($transfers as $transfer) {
                $own = $requests->get($transfer->id) ?? $this->requestFor($transfer, $now);

                foreach ($own->values() as $i => $request) {
                    if (! $done->has($request->id)) {
                        $this->openRound($transfer, $request, $i + 1, $i === $own->count() - 1, $setup, $roles, $now);
                    }
                }
            }
        });

        DB::table('approval_requests')->where('subject_type', self::TYPE)->whereNull('flow_type')->update(['flow_type' => self::TYPE]);

        // They were for whoever held HOU Operation's step; its approver now has the request itself
        DB::table('notifications')->where('type', 'App\Notifications\LocalTransferNotice')->whereNull('read_at')
            ->where('data', 'like', '%pending your verification%')->update(['read_at' => $now]);
    }

    /**
     * Back to HOU Operation's step on the transfer (hou_*, of its last round) and the CEO's on its request, with what
     * was decided since. A draft waits for HOU Operation again. Steps of other names, added since, are lost.
     */
    public function down(): void
    {
        $steps = DB::table('approval_request_steps as s')->join('approval_flow_steps as f', 'f.id', '=', 's.approval_flow_step_id')
            ->where('s.subject_type', self::TYPE)->whereNotNull('s.approval_request_id')->orderBy('s.approval_request_id')->get(['s.*', 'f.legacy_key'])->groupBy('legacy_key');
        $requests = fn () => DB::table('approval_requests')->where('subject_type', self::TYPE);

        foreach ($steps->get('hou_verified', collect())->keyBy('subject_id') as $transferId => $step) {
            $done = in_array($step->outcome, ['approved', 'rejected'], true);
            DB::table('local_transfers')->where('id', $transferId)->update([
                'hou_outcome' => $done ? ($step->outcome === 'approved' ? 'verified' : 'rejected') : null, 'hou_user_id' => $done ? $step->decided_by_id : null,
                'hou_by' => $done ? $step->decided_by_name : null, 'hou_at' => $done ? $step->decided_at : null, 'hou_note' => $done ? $step->note : null,
            ]);
        }
        foreach ($steps->get('ceo_approved', collect())->whereNotNull('reached_at') as $step) {
            $requests()->where('id', $step->approval_request_id)->whereNull('reached_ceo_at')->update(['reached_ceo_at' => $step->reached_at]);
        }

        $requests()->where('status', 'approved')->whereNull('reached_ceo_at')->update(['reached_ceo_at' => DB::raw('decided_at')]);
        $requests()->where('status', 'pending')->whereNull('reached_ceo_at')->update(['status' => 'in_progress']);
        $requests()->where('status', 'taken_back')->update(['status' => 'withdrawn']);
        DB::table('local_transfers')->where('status', 'requested')->update(['approval_step' => 'hou_verified']);
        DB::table('local_transfers')->where('status', 'requested')->whereIn('id', $requests()->where('status', 'pending')->select('subject_id'))->update(['approval_step' => 'ceo_approved']);
        DB::table('local_transfers')->where('status', 'draft')->update(['status' => 'requested', 'approval_step' => 'hou_verified', 'hou_outcome' => null]);
        DB::table('approval_request_steps')->where('subject_type', self::TYPE)->delete();
    }

    /**
     * The steps of local transfers, by the key each had before. Each is approved by who does it as of now: the approver
     * there already if they still do, or the first who does.
     *
     * @return Collection<string, object>
     */
    private function setup(Carbon $now): Collection
    {
        $users = DB::table('users')->whereNull('deactivated_at')->orderBy('id')->get();
        $list = fn (?string $json): array => (array) (json_decode((string) $json, true) ?? []);
        $doers = [
            'hou_verified' => $users->filter(fn (object $user) => in_array($user->role, ['staff', 'management'], true) && $user->position === 'hou_operation'
                && in_array('local-transfer', $list($user->modules), true) && ! in_array('local-transfer', $list($user->view_only_modules), true)),
            'ceo_approved' => $users->where('rank', 'ceo'),
        ];
        $flowId = DB::table('approval_flows')->where('type', self::TYPE)->value('id');
        $steps = DB::table('approval_flow_steps')->where('approval_flow_id', $flowId)->whereNull('retired_at')->orderBy('sort')->get()->keyBy('legacy_key');

        foreach ($doers as $key => $who) {
            $step = $steps->get($key);
            $approver = $who->first();
            if (! $step || ! $approver || $who->contains('id', $step->approver_id)) {
                continue;
            }

            DB::table('approval_flow_steps')->where('id', $step->id)->update(['approver_id' => $approver->id, 'updated_at' => $now]);
            DB::table('approval_flow_step_changes')->insert([
                'approval_flow_step_id' => $step->id,
                'from_user_id' => $step->approver_id, 'from_name' => $step->approver_id ? DB::table('users')->where('id', $step->approver_id)->value('name') : null,
                'to_user_id' => $approver->id, 'to_name' => $approver->name,
                'changed_by_name' => 'SKIM (automatic)', 'note' => 'They did this step as local transfers moved to these steps.', 'changed_at' => $now,
            ]);
            $step->approver_id = $approver->id;
        }

        return $steps;
    }

    /**
     * The request of a transfer that has none, though it was sent: one waiting for HOU Operation, or that they rejected.
     *
     * @return Collection<int, object>
     */
    private function requestFor(object $transfer, Carbon $now): Collection
    {
        $waiting = $transfer->status === 'requested';

        if (! $waiting && $transfer->hou_outcome !== 'rejected') {
            return collect();
        }
        if ($transfer->requested_by_id === null) {
            if ($waiting) {
                DB::table('local_transfers')->where('id', $transfer->id)->update(['status' => 'draft']);
            }

            return collect();
        }

        $id = DB::table('approval_requests')->insertGetId([
            'subject_type' => self::TYPE, 'subject_id' => $transfer->id, 'flow_type' => self::TYPE,
            'requested_by' => $transfer->requested_by_id, 'requested_by_name' => $transfer->requested_by_name,
            'requested_at' => $transfer->created_at ?? $transfer->submitted_at,
            'created_at' => $now, 'updated_at' => $now,
        ] + ($waiting ? ['status' => 'in_progress'] : [
            'status' => 'rejected', 'decided_by' => $transfer->hou_user_id, 'decided_by_name' => $transfer->hou_by,
            'decided_at' => $transfer->hou_at, 'decision_note' => $this->note($transfer->hou_note),
        ]));

        return DB::table('approval_requests')->where('id', $id)->get();
    }

    /**
     * The steps of $request's round, as they were when it was sent and as each was decided. HOU Operation's belongs to
     * the transfer's last request.
     *
     * @param  Collection<string, object>  $setup
     * @param  Collection<int, string>  $roles  by user
     */
    private function openRound(object $transfer, object $request, int $round, bool $isLast, Collection $setup, Collection $roles, Carbon $now): void
    {
        $houActed = $isLast && $transfer->hou_outcome !== null;
        $waitsForHou = $request->status === 'in_progress' && ! $houActed;
        // Until 22 Dec a request started when HOU Operation had verified the transfer, not when it was asked for
        $requestedAt = $houActed && $transfer->requested_by_id !== null && $transfer->created_at !== null && $request->requested_at >= $transfer->hou_at
            ? $transfer->created_at : $request->requested_at;
        $as = fn (?int $userId): string => $roles->get($userId) === 'super_admin' ? 'super_admin' : 'approver';
        $steps = [];

        if ($houActed || $waitsForHou || ($request->status === 'withdrawn' && $request->reached_ceo_at === null)) {
            $steps['hou_verified'] = ['reached_at' => $requestedAt] + ($houActed ? [
                'outcome' => $transfer->hou_outcome === 'verified' ? 'approved' : 'rejected', 'decided_by_id' => $transfer->hou_user_id, 'decided_by_name' => $transfer->hou_by,
                'capacity' => $as($transfer->hou_user_id), 'note' => $this->note($transfer->hou_note), 'decided_at' => $transfer->hou_at,
            ] : []);
        }

        $reachedCeoAt = $request->reached_ceo_at ?? ($request->status === 'in_progress' && $houActed && $transfer->hou_outcome === 'verified' ? $transfer->hou_at : null);
        $decidedByCeo = $reachedCeoAt !== null && in_array($request->status, ['approved', 'rejected'], true);
        $steps['ceo_approved'] = ['reached_at' => $reachedCeoAt] + ($decidedByCeo ? [
            'outcome' => $request->status, 'decided_by_id' => $request->decided_by, 'decided_by_name' => $request->decided_by_name,
            'capacity' => $as($request->decided_by), 'note' => $request->decision_note, 'decided_at' => $request->decided_at,
        ] : []);

        $sort = 0;
        foreach ($steps as $key => $step) {
            DB::table('approval_request_steps')->insert($step + [
                'approval_request_id' => $request->id, 'subject_type' => self::TYPE, 'subject_id' => $transfer->id, 'round' => $round,
                'approval_flow_step_id' => $setup->get($key)?->id, 'sort' => ++$sort,
                'name' => $setup->get($key)?->name ?? ['hou_verified' => 'Verified by HOU Operation', 'ceo_approved' => 'Approved by CEO'][$key],
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        DB::table('approval_requests')->where('id', $request->id)->update(['round' => $round, 'requested_at' => $requestedAt] + ($request->status === 'in_progress' ? ['status' => 'pending'] : []));

        if ($waitsForHou && ($step = $setup->get('hou_verified')) && $step->approver_id) {
            $this->tell($step, $transfer, $request, $now);
        }
    }

    /** The approver of HOU Operation's step has $request waiting for them: in their notifications, as when one is sent. */
    private function tell(object $step, object $transfer, object $request, Carbon $now): void
    {
        $names = DB::table('contractors')->whereIn('id', [$transfer->from_contractor_id, $transfer->to_contractor_id])->pluck('name', 'id');
        $workers = $transfer->workers_count.' '.($transfer->worker_type === 'outsource' ? 'outsource ' : '').Str::plural('worker', $transfer->workers_count);
        $summary = "{$workers} from {$names->get($transfer->from_contractor_id)} to {$names->get($transfer->to_contractor_id)}";

        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => 'App\Notifications\ApprovalRequested', 'notifiable_type' => 'App\Models\User', 'notifiable_id' => $step->approver_id,
            'data' => json_encode([
                'kind' => 'approval', 'approval_request_id' => $request->id, 'icon' => 'handshake', 'color' => 'amber',
                'title' => "Local transfer {$transfer->reference_no} needs your approval",
                'text' => Str::finish($summary, '.')." Requested by {$request->requested_by_name}. Your step: {$step->name}.",
            ]),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function note(?string $note): ?string
    {
        return $note === null ? null : mb_substr($note, 0, 500);
    }
};
