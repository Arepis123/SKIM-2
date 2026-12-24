<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * VDR batches move to the approval setup (Configuration > Approval Steps). Received and Processed, the chain's first two
 * steps, are statuses ticked on the batch now (received_*, processed_*); its other three are its approval steps, whose
 * approvers are those who do them as of now. Every round a batch was sent in gets its steps, from vdr_approval_steps,
 * and a request if it had none and it is known who sent it. The CEO's rejections sent the batch back to Operation, so
 * they are returns.
 *
 * One waiting for HOU Operation, Finance or the CEO waits at that step, whose approver is told. One waiting to be
 * received is a draft again, and one waiting to be processed is received: their request ends (taken back by SKIM), as
 * ticking Processed sends them now, and those who tick are told.
 *
 * Plain queries, so later changes to the models can't change what this does; it skips the rounds done already, so it can
 * run again. vdr_approval_steps stays as it is.
 */
return new class extends Migration
{
    private const TYPE = 'vdr_batch';

    private const SKIM = 'SKIM (automatic)';

    /** The steps still approvals, in order: the name each had, if the setup no longer has it. */
    private const STEPS = ['hou_verified' => 'Verified by HOU Operation', 'finance_verified' => 'Verified by Finance', 'ceo_approved' => 'Approved by CEO'];

    /** @var Collection<int, string> each user's role */
    private Collection $roles;

    public function up(): void
    {
        $now = now();
        $setup = $this->setup($now);
        $this->roles = DB::table('users')->pluck('role', 'id');
        $toTick = ['received' => [], 'processed' => []];

        DB::table('vdr_batches')->where('approval_round', '>', 0)->chunkById(500, function (Collection $batches) use ($now, $setup, &$toTick) {
            $ids = $batches->pluck('id');
            $acted = DB::table('vdr_approval_steps')->whereIn('vdr_batch_id', $ids)->orderBy('acted_at')->orderBy('id')->get()->groupBy('vdr_batch_id');
            $requests = DB::table('approval_requests')->where('subject_type', self::TYPE)->whereIn('subject_id', $ids)->orderBy('id')->get()->groupBy('subject_id');
            $done = DB::table('approval_request_steps')->where('subject_type', self::TYPE)->whereIn('subject_id', $ids)->distinct()->get(['subject_id', 'round'])->groupBy('subject_id');

            foreach ($batches as $batch) {
                $rounds = ($acted->get($batch->id) ?? collect())->groupBy('round');

                foreach (range(1, $batch->approval_round) as $round) {
                    if (! ($done->get($batch->id) ?? collect())->contains('round', $round)) {
                        $request = ($requests->get($batch->id) ?? collect())->where('round', $round)->last();
                        $this->openRound($batch, $round, ($rounds->get($round) ?? collect())->keyBy('step'), $request, $setup, $now);
                    }
                }

                $status = $this->tick($batch, ($rounds->get($batch->approval_round) ?? collect())->keyBy('step'));
                if ($status !== $batch->status) {
                    $toTick[$status === 'draft' ? 'received' : 'processed'][] = $batch->batch_no;
                }
            }
        });

        DB::table('approval_requests')->where('subject_type', self::TYPE)->whereNull('flow_type')->update(['flow_type' => self::TYPE]);

        // They were for whoever held those steps; the approver now has the request itself
        DB::table('notifications')->where('type', 'App\Notifications\VdrBatchNotice')->whereNull('read_at')
            ->where('data', 'like', '%is waiting for you: Verified by%')->update(['read_at' => $now]);

        $this->tellOperation($toTick, $now);
    }

    /**
     * Back to the five steps on the batch, with what was ticked and decided since. A batch received waits to be
     * processed; one SKIM made a draft waits to be received. Steps added since, and who ticked Received and Processed in
     * the rounds before the last, are lost.
     */
    public function down(): void
    {
        $now = now();
        $steps = DB::table('approval_request_steps as s')->leftJoin('approval_flow_steps as f', 'f.id', '=', 's.approval_flow_step_id')
            ->where('s.subject_type', self::TYPE)->orderBy('s.sort')->get(['s.*', 'f.legacy_key'])->groupBy('subject_id');
        $requests = DB::table('approval_requests')->where('subject_type', self::TYPE)->orderBy('round')->orderBy('id')->get()->groupBy('subject_id');

        foreach (DB::table('vdr_batches')->orderBy('id')->get() as $batch) {
            $own = $steps->get($batch->id) ?? collect();
            $last = ($requests->get($batch->id) ?? collect())->last();
            $round = max($batch->approval_round, (int) $own->max('round'));

            foreach ($own->whereNotNull('outcome')->whereNotNull('legacy_key') as $step) {
                $this->record($batch->id, $step->round, $step->legacy_key, $step->outcome === 'approved' ? 'done' : 'returned', $step->decided_by_id, $step->decided_by_name, $step->note, $step->decided_at, $now);
            }

            $madeDraft = $last?->status === 'taken_back' && $last->decided_by_name === self::SKIM;
            // Received again since, or for the first time: a round of its own
            $newRound = $batch->status === 'received' && ! $madeDraft;
            $round += $newRound ? 1 : 0;
            foreach (['received', 'processed'] as $status) {
                if ($batch->{"{$status}_at"} !== null) {
                    $this->record($batch->id, $round, $status, 'done', $batch->{"{$status}_by_id"}, $batch->{"{$status}_by"}, null, $batch->{"{$status}_at"}, $now);
                }
            }

            $waitsAt = match ($batch->status) {
                'in_approval' => $own->where('round', $round)->whereNotNull('reached_at')->whereNull('outcome')->first()?->legacy_key ?? 'hou_verified',
                'received' => 'processed',
                'draft' => $madeDraft ? 'received' : null,
                default => null,
            };
            DB::table('vdr_batches')->where('id', $batch->id)->update(['approval_round' => $round, 'approval_step' => $waitsAt]
                + ($waitsAt ? ['status' => 'in_approval'] : [])
                + ($last || $newRound ? ['sent_by_id' => $newRound ? $batch->received_by_id : $last->requested_by] : []));

            if ($waitsAt && $madeDraft) {
                DB::table('approval_requests')->where('id', $last->id)->update(['status' => 'in_progress', 'decided_by_name' => null, 'decided_at' => null, 'decision_note' => null]);
            } elseif ($newRound && $batch->received_by_id) {
                DB::table('approval_requests')->insert([
                    'subject_type' => self::TYPE, 'subject_id' => $batch->id, 'flow_type' => self::TYPE, 'round' => $round, 'requested_by' => $batch->received_by_id,
                    'requested_by_name' => $batch->received_by, 'requested_at' => $batch->received_at, 'status' => 'in_progress', 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            foreach ($own->where('legacy_key', 'ceo_approved')->whereNotNull('reached_at') as $step) {
                DB::table('approval_requests')->where('id', $step->approval_request_id)->whereNull('reached_ceo_at')->update(['reached_ceo_at' => $step->reached_at]);
            }
        }

        $requests = fn () => DB::table('approval_requests')->where('subject_type', self::TYPE);
        $requests()->where('status', 'approved')->whereNull('reached_ceo_at')->update(['reached_ceo_at' => DB::raw('decided_at')]);
        $requests()->where('status', 'pending')->whereNull('reached_ceo_at')->update(['status' => 'in_progress']);
        $requests()->where('status', 'returned')->whereNotNull('reached_ceo_at')->update(['status' => 'rejected']);
        $requests()->where('status', 'taken_back')->update(['status' => 'withdrawn']);
        DB::table('approval_request_steps')->where('subject_type', self::TYPE)->delete();
    }

    /**
     * The steps of VDR batches, by the key each had before. Each is approved by who does it as of now: the approver there
     * already if they still do, or the first who does.
     *
     * @return Collection<string, object>
     */
    private function setup(Carbon $now): Collection
    {
        $users = DB::table('users')->whereNull('deactivated_at')->orderBy('id')->get();
        $list = fn (?string $json): array => (array) (json_decode((string) $json, true) ?? []);
        $inPosition = fn (string $position): Collection => $users->filter(fn (object $user) => in_array($user->role, ['staff', 'management'], true) && $user->position === $position
            && in_array('vdr', $list($user->modules), true) && ! in_array('vdr', $list($user->view_only_modules), true));
        $doers = ['hou_verified' => $inPosition('hou_operation'), 'finance_verified' => $inPosition('finance'), 'ceo_approved' => $users->where('rank', 'ceo')];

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
                'changed_by_name' => self::SKIM, 'note' => 'They did this step as VDR batches moved to these steps.', 'changed_at' => $now,
            ]);
            $step->approver_id = $approver->id;
        }

        return $steps;
    }

    /**
     * The steps of $batch's round, as each was done ($acted, by step), on the round's request.
     *
     * @param  Collection<string, object>  $acted
     * @param  Collection<string, object>  $setup
     */
    private function openRound(object $batch, int $round, Collection $acted, ?object $request, Collection $setup, Carbon $now): void
    {
        $waitsAt = $round === (int) $batch->approval_round && $batch->status === 'in_approval' ? $batch->approval_step : null;
        $return = $acted->firstWhere('outcome', 'returned');
        $approved = $acted->get('ceo_approved')?->outcome === 'done' ? $acted->get('ceo_approved') : null;
        // Each step was reached as the one before it was done
        $reachedAt = $acted->get('processed')?->outcome === 'done' ? $acted->get('processed')->acted_at : null;

        [$status, $end] = match (true) {
            isset(self::STEPS[$waitsAt]) => ['pending', null],
            $waitsAt !== null => ['taken_back', (object) ['user_id' => null, 'by_name' => self::SKIM, 'acted_at' => $now, 'comment' => 'Received and Processed are ticked before it is sent for approval now.']],
            $return !== null => ['returned', $return],
            $approved !== null => ['approved', $approved],
            default => [$request?->status, null],
        };
        $requestId = $this->request($batch, $round, $acted, $request, $status, $end, $now);

        $sort = 0;
        foreach (self::STEPS as $key => $name) {
            $step = $acted->get($key);
            DB::table('approval_request_steps')->insert([
                'approval_request_id' => $requestId, 'subject_type' => self::TYPE, 'subject_id' => $batch->id, 'round' => $round,
                'approval_flow_step_id' => $setup->get($key)?->id, 'sort' => ++$sort, 'name' => $setup->get($key)?->name ?? $name,
                'reached_at' => $step !== null || $waitsAt === $key ? ($reachedAt ?? $request?->requested_at ?? $step?->acted_at ?? $now) : null,
                'created_at' => $now, 'updated_at' => $now,
            ] + ($step ? [
                'outcome' => $step->outcome === 'done' ? 'approved' : 'returned', 'decided_by_id' => $step->user_id, 'decided_by_name' => mb_substr($step->by_name, 0, 100),
                'capacity' => $this->roles->get($step->user_id) === 'super_admin' ? 'super_admin' : 'approver', 'note' => $this->note($step->comment), 'decided_at' => $step->acted_at,
            ] : []));
            $reachedAt = $step?->outcome === 'done' ? $step->acted_at : null;
        }

        $waiting = $setup->get($waitsAt);
        if ($requestId && $waiting?->approver_id && $waitsAt !== 'ceo_approved') {
            $this->tell($waiting, $batch, $requestId, $now);
        }
    }

    /**
     * The request of $batch's round as it stands now, made if there was none: asked for by who sent the batch, or who
     * processed or received it in that round. Null when no one is known: its steps are kept without one.
     *
     * @param  Collection<string, object>  $acted
     */
    private function request(object $batch, int $round, Collection $acted, ?object $request, ?string $status, ?object $end, Carbon $now): ?int
    {
        $decision = ['status' => $status] + ($end ? [
            'decided_by' => $end->user_id, 'decided_by_name' => $end->by_name, 'decided_at' => $end->acted_at, 'decision_note' => $this->note($end->comment),
        ] : []);

        if ($request) {
            DB::table('approval_requests')->where('id', $request->id)->update($decision);

            return $request->id;
        }

        $first = $acted->get('processed') ?? $acted->get('received') ?? $acted->first();
        $sender = ($round === (int) $batch->approval_round ? $batch->sent_by_id : null) ?? $first?->user_id;
        if ($status === null || $sender === null) {
            return null;
        }

        return DB::table('approval_requests')->insertGetId($decision + [
            'subject_type' => self::TYPE, 'subject_id' => $batch->id, 'flow_type' => self::TYPE, 'round' => $round,
            'requested_by' => $sender, 'requested_by_name' => DB::table('users')->where('id', $sender)->value('name'),
            'requested_at' => $first?->acted_at ?? $batch->updated_at ?? $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * Who ticked Received and Processed in the batch's last round, and the status it has now: a draft has neither ticked.
     * One in approval with no request, as no one is known to have sent it, is received, to be processed (and sent) again.
     *
     * @param  Collection<string, object>  $acted  the last round's, by step
     * @return string its status now
     */
    private function tick(object $batch, Collection $acted): string
    {
        $status = match (true) {
            $batch->status !== 'in_approval' || $batch->approval_step === null => $batch->status,
            $batch->approval_step === 'received' => 'draft',
            $batch->approval_step === 'processed' => 'received',
            DB::table('approval_requests')->where('subject_type', self::TYPE)->where('subject_id', $batch->id)->where('status', 'pending')->doesntExist() => 'received',
            default => 'in_approval',
        };
        $ticks = [];

        foreach (['received', 'processed'] as $tick) {
            $done = $acted->get($tick);
            if ($done?->outcome === 'done' && $batch->{"{$tick}_at"} === null && $status !== 'draft' && ! ($status === 'received' && $tick === 'processed')) {
                $ticks += ["{$tick}_at" => $done->acted_at, "{$tick}_by_id" => $done->user_id, "{$tick}_by" => $done->by_name];
            }
        }

        DB::table('vdr_batches')->where('id', $batch->id)->update(['status' => $status, 'approval_step' => null] + $ticks);

        return $status;
    }

    /** The approver of $step has the request waiting for them: in their notifications, as when one reaches them. */
    private function tell(object $step, object $batch, int $requestId, Carbon $now): void
    {
        $workorder = DB::table('vdr_workorders')->where('id', $batch->vdr_workorder_id)->first();
        $workers = DB::table('vdr_batch_workers')->where('vdr_batch_id', $batch->id)->count();
        $by = DB::table('approval_requests')->where('id', $requestId)->value('requested_by_name');

        $this->notify($step->approver_id, 'App\Notifications\ApprovalRequested', [
            'kind' => 'approval', 'approval_request_id' => $requestId, 'icon' => 'id-card-lanyard', 'color' => 'amber',
            'title' => "VDR batch {$batch->batch_no} needs your approval",
            'text' => $workers.' '.Str::plural('worker', $workers)." from {$batch->country} for ".DB::table('contractors')->where('id', $workorder->contractor_id)->value('name')
                ." (workorder {$workorder->workorder_no}). Requested by {$by}. Your step: {$step->name}.",
        ], $now);
    }

    /**
     * Those who tick Received or Processed hear once which batches wait for it, as they were in approval until now.
     *
     * @param  array{received: list<int>, processed: list<int>}  $toTick  batch numbers
     */
    private function tellOperation(array $toTick, Carbon $now): void
    {
        $names = fn (array $numbers): string => implode(', ', array_slice($numbers, 0, 5)).(count($numbers) > 5 ? ' and '.(count($numbers) - 5).' more' : '');
        $lines = collect(['received' => 'To be received (drafts again)', 'processed' => 'To be processed'])
            ->filter(fn (string $line, string $tick) => $toTick[$tick] !== [])->map(fn (string $line, string $tick) => "{$line}: {$names($toTick[$tick])}.");
        if ($lines->isEmpty()) {
            return;
        }

        $users = DB::table('status_list_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->whereNull('u.deactivated_at')
            ->whereIn('m.list_key', ['vdr.received', 'vdr.processed'])->distinct()->pluck('u.id');
        foreach ($users as $userId) {
            $this->notify($userId, 'App\Notifications\SystemAlert', [
                'kind' => 'alert', 'key' => 'vdr-ticks-before-approval', 'icon' => 'triangle-exclamation-point', 'color' => 'amber',
                'title' => 'VDR batches are received and processed before their approval now',
                'text' => 'Ticking Processed on a batch sends it to its approvers. '.$lines->implode(' '), 'url' => '/vdr/workorders', 'action' => 'Open VDR',
            ], $now);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function notify(int $userId, string $type, array $data, Carbon $now): void
    {
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => $type, 'notifiable_type' => 'App\Models\User', 'notifiable_id' => $userId,
            'data' => json_encode($data), 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** A step of a round done, unless it is there already (down()). */
    private function record(int $batchId, int $round, string $step, string $outcome, ?int $userId, ?string $by, ?string $comment, ?string $at, Carbon $now): void
    {
        $key = ['vdr_batch_id' => $batchId, 'round' => $round, 'step' => $step];

        if (DB::table('vdr_approval_steps')->where($key)->doesntExist()) {
            DB::table('vdr_approval_steps')->insert($key + ['outcome' => $outcome, 'user_id' => $userId, 'by_name' => (string) $by, 'comment' => $comment, 'acted_at' => $at ?? $now, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    private function note(?string $note): ?string
    {
        return $note === null ? null : mb_substr($note, 0, 500);
    }
};
