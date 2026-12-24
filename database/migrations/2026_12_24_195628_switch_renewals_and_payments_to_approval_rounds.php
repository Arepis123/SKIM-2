<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PLKS renewals, outsource renewals and payment requests move to the approval setup (Configuration > Approval Steps).
 * Processed, a renewal's first step, is a status ticked on it now (processed_*); the other steps are its approval steps,
 * whose approvers are those who do them as of now. Every round one was sent in gets its steps, from its own steps table,
 * and a request if it had none and it is known who sent it: a FOMEMA payment never had one, as only Finance approved it.
 * The CEO's rejections sent a renewal or payment request back to Operation, so they are returns.
 *
 * One waiting for Finance, HOU Operation or the CEO (or a payment request to be checked) waits at that step, whose
 * approver is told. A renewal waiting to be processed is a draft again: its request ends (taken back by SKIM), as ticking
 * Processed sends it now, and those who tick are told.
 *
 * Plain queries, so later changes to the models can't change what this does; it skips the rounds done already, so it can
 * run again. The old steps tables stay as they are.
 */
return new class extends Migration
{
    private const SKIM = 'SKIM (automatic)';

    private const RENEWAL_STEPS = ['finance_verified' => 'Verified by Finance', 'hou_verified' => 'Verified by HOU Operation', 'ceo_approved' => 'Approved by CEO'];

    /**
     * By subject type: its table; its old steps' table and column for it; whether Processed is ticked on it before its
     * approval; and the notice its staff got.
     */
    private const SUBJECTS = [
        'permit_renewal' => ['table' => 'permit_renewals', 'steps' => 'permit_renewal_approval_steps', 'column' => 'permit_renewal_id', 'processed' => true, 'notice' => 'PermitRenewalNotice'],
        'outsource_renewal' => ['table' => 'outsource_renewals', 'steps' => 'outsource_renewal_approval_steps', 'column' => 'outsource_renewal_id', 'processed' => true, 'notice' => 'OutsourceRenewalNotice'],
        'payment_request' => ['table' => 'payment_requests', 'steps' => 'payment_request_approval_steps', 'column' => 'payment_request_id', 'processed' => false, 'notice' => 'PaymentRequestNotice'],
    ];

    /** The steps still approvals, by approval type, in order: the name each had, if the setup no longer has it. */
    private const STEPS = [
        'permit_renewal' => self::RENEWAL_STEPS,
        'outsource_renewal' => self::RENEWAL_STEPS,
        'payment_lanjutan' => ['checked' => 'Checked by Operation'] + self::RENEWAL_STEPS,
        'payment_fomema' => ['finance_approved' => 'Approved by Finance'],
        'payment_fomema_appeal' => ['finance_approved' => 'Approved by Finance'],
    ];

    private const PURPOSES = ['fomema' => 'FOMEMA checkup', 'fomema_appeal' => 'FOMEMA appeal', 'lanjutan' => 'Lanjutan'];

    /** @var Collection<int, string> each user's role */
    private Collection $roles;

    public function up(): void
    {
        $now = now();
        $setup = $this->setup($now);
        $this->roles = DB::table('users')->pluck('role', 'id');
        $toProcess = [];

        foreach (self::SUBJECTS as $type => $subject) {
            DB::table($subject['table'])->where('approval_round', '>', 0)->chunkById(500, function (Collection $records) use ($type, $subject, $setup, $now, &$toProcess) {
                $ids = $records->pluck('id');
                $acted = DB::table($subject['steps'])->whereIn($subject['column'], $ids)->orderBy('acted_at')->orderBy('id')->get()->groupBy($subject['column']);
                $requests = DB::table('approval_requests')->where('subject_type', $type)->whereIn('subject_id', $ids)->orderBy('id')->get()->groupBy('subject_id');
                $done = DB::table('approval_request_steps')->where('subject_type', $type)->whereIn('subject_id', $ids)->distinct()->get(['subject_id', 'round'])->groupBy('subject_id');

                foreach ($records as $record) {
                    $rounds = ($acted->get($record->id) ?? collect())->groupBy('round');

                    foreach (range(1, $record->approval_round) as $round) {
                        if (! ($done->get($record->id) ?? collect())->contains('round', $round)) {
                            $request = ($requests->get($record->id) ?? collect())->where('round', $round)->last();
                            $this->openRound($type, $record, $round, ($rounds->get($round) ?? collect())->keyBy('step'), $request, $setup, $now);
                        }
                    }

                    if ($this->settle($type, $record, $rounds->get($record->approval_round)?->firstWhere('step', 'processed'))) {
                        $toProcess[$type][] = $record->workorder_no;
                    }
                }
            });

            foreach ($type === 'payment_request' ? array_keys(self::PURPOSES) : [null] as $purpose) {
                DB::table('approval_requests')->where('subject_type', $type)->whereNull('flow_type')
                    ->when($purpose, fn ($query) => $query->whereIn('subject_id', DB::table('payment_requests')->where('purpose', $purpose)->select('id')))
                    ->update(['flow_type' => $purpose ? "payment_{$purpose}" : $type]);
            }

            // They were for whoever held those steps; the approver now has the request itself
            DB::table('notifications')->where('type', 'App\Notifications\\'.$subject['notice'])->whereNull('read_at')
                ->where('data', 'like', '%is waiting for you: %')->update(['read_at' => $now]);
        }

        $this->tellProcessors($toProcess, $now);
    }

    /**
     * Back to the steps on the renewal or payment request, with what was ticked and decided since. A renewal SKIM made
     * a draft waits to be processed. Steps added since, who ticked Processed in the rounds before the last, and the
     * requests of FOMEMA payments are lost.
     */
    public function down(): void
    {
        $now = now();

        foreach (self::SUBJECTS as $type => $subject) {
            $steps = DB::table('approval_request_steps as s')->leftJoin('approval_flow_steps as f', 'f.id', '=', 's.approval_flow_step_id')
                ->where('s.subject_type', $type)->orderBy('s.sort')->get(['s.*', 'f.legacy_key'])->groupBy('subject_id');
            $requests = DB::table('approval_requests')->where('subject_type', $type)->orderBy('round')->orderBy('id')->get()->groupBy('subject_id');

            foreach (DB::table($subject['table'])->orderBy('id')->get() as $record) {
                $own = $steps->get($record->id) ?? collect();
                $last = ($requests->get($record->id) ?? collect())->last();
                $round = max($record->approval_round, (int) $own->max('round'));

                foreach ($own->whereNotNull('outcome')->whereNotNull('legacy_key') as $step) {
                    $this->record($subject, $record->id, $step->round, $step->legacy_key, $step->outcome === 'approved' ? 'done' : 'returned', $step->decided_by_id, $step->decided_by_name, $step->note, $step->decided_at, $now);
                }
                if ($subject['processed'] && $record->processed_at !== null) {
                    $this->record($subject, $record->id, $round, 'processed', 'done', $record->processed_by_id, $record->processed_by, null, $record->processed_at, $now);
                }

                $madeDraft = $subject['processed'] && in_array($record->status, ['draft', 'fomema'], true) && $last?->status === 'taken_back' && $last->decided_by_name === self::SKIM;
                $waitsAt = match (true) {
                    $record->status === 'in_approval' => $own->where('round', $round)->whereNotNull('reached_at')->whereNull('outcome')->first()?->legacy_key ?? array_key_first(self::STEPS[$this->flowType($type, $record)]),
                    $madeDraft => 'processed',
                    default => null,
                };
                DB::table($subject['table'])->where('id', $record->id)->update(['approval_round' => $round, 'approval_step' => $waitsAt]
                    + ($madeDraft ? ['status' => 'in_approval'] : [])
                    + ($last?->requested_by ? ['sent_by_id' => $last->requested_by] : []));

                if ($madeDraft) {
                    DB::table('approval_requests')->where('id', $last->id)->update(['status' => 'in_progress', 'decided_by_name' => null, 'decided_at' => null, 'decision_note' => null]);
                }
                foreach ($own->where('legacy_key', 'ceo_approved')->whereNotNull('reached_at') as $step) {
                    DB::table('approval_requests')->where('id', $step->approval_request_id)->whereNull('reached_ceo_at')->update(['reached_ceo_at' => $step->reached_at]);
                }
            }

            DB::table('approval_request_steps')->where('subject_type', $type)->delete();
            $kept = fn () => DB::table('approval_requests')->where('subject_type', $type);
            if ($type === 'payment_request') {
                $fomema = $kept()->where('flow_type', '!=', 'payment_lanjutan')->pluck('id');
                foreach ($fomema as $id) {
                    $this->aboutRequest($id)->delete();
                }
                $kept()->whereIn('id', $fomema)->delete();
            }
            $kept()->where('status', 'approved')->whereNull('reached_ceo_at')->update(['reached_ceo_at' => DB::raw('decided_at')]);
            $kept()->where('status', 'pending')->whereNull('reached_ceo_at')->update(['status' => 'in_progress']);
            $kept()->where('status', 'returned')->whereNotNull('reached_ceo_at')->update(['status' => 'rejected']);
            $kept()->where('status', 'taken_back')->update(['status' => 'withdrawn']);
        }
    }

    /**
     * The steps of each approval type, by the key each had before. Each is approved by who does it as of now: the
     * approver there already if they still do, or the first who does.
     *
     * @return Collection<string, Collection<string, object>>
     */
    private function setup(Carbon $now): Collection
    {
        $users = DB::table('users')->whereNull('deactivated_at')->orderBy('id')->get();
        $list = fn (?string $json): array => (array) (json_decode((string) $json, true) ?? []);
        $inPosition = fn (string $position): Collection => $users->filter(fn (object $user) => in_array($user->role, ['staff', 'management'], true) && $user->position === $position
            && in_array('renewal', $list($user->modules), true) && ! in_array('renewal', $list($user->view_only_modules), true));
        $doers = [
            'checked' => $inPosition('operation'), 'finance_verified' => $inPosition('finance'), 'finance_approved' => $inPosition('finance'),
            'hou_verified' => $inPosition('hou_operation'), 'ceo_approved' => $users->where('rank', 'ceo'),
        ];

        return collect(self::STEPS)->map(function (array $names, string $flowType) use ($doers, $now) {
            $flowId = DB::table('approval_flows')->where('type', $flowType)->value('id');
            $steps = DB::table('approval_flow_steps')->where('approval_flow_id', $flowId)->whereNull('retired_at')->orderBy('sort')->get()->keyBy('legacy_key');

            foreach (array_intersect_key($doers, $names) as $key => $who) {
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
                    'changed_by_name' => self::SKIM, 'note' => 'They did this step as renewals and payment requests moved to these steps.', 'changed_at' => $now,
                ]);
                $step->approver_id = $approver->id;
            }

            return $steps;
        });
    }

    /**
     * The steps of a round $record was sent in, as each was done ($acted, by step), on the round's request.
     *
     * @param  Collection<string, object>  $acted
     * @param  Collection<string, Collection<string, object>>  $setup
     */
    private function openRound(string $type, object $record, int $round, Collection $acted, ?object $request, Collection $setup, Carbon $now): void
    {
        $flowType = $this->flowType($type, $record);
        $names = self::STEPS[$flowType];
        $steps = $setup->get($flowType);
        $waitsAt = $round === (int) $record->approval_round && $record->status === 'in_approval' ? $record->approval_step : null;
        $return = $acted->firstWhere('outcome', 'returned');
        $lastStep = $acted->get(array_key_last($names));
        $first = $acted->get('processed') ?? $acted->get('received') ?? $acted->first();
        // Each step was reached as the one before it was done: a renewal's first once processed, a payment's as it was sent
        $reachedAt = self::SUBJECTS[$type]['processed']
            ? ($acted->get('processed')?->outcome === 'done' ? $acted->get('processed')->acted_at : null)
            : ($request?->requested_at ?? ($round === 1 ? $record->created_at : $first?->acted_at));

        [$status, $end] = match (true) {
            isset($names[$waitsAt]) => ['pending', null],
            $waitsAt !== null => ['taken_back', (object) ['user_id' => null, 'by_name' => self::SKIM, 'acted_at' => $now, 'comment' => 'Processed is ticked before it is sent for approval now.']],
            $return !== null => ['returned', $return],
            $lastStep?->outcome === 'done' => ['approved', $lastStep],
            default => [$request?->status, null],
        };
        $requestId = $this->request($type, $flowType, $record, $round, $first, $reachedAt, $request, $status, $end, $now);

        $sort = 0;
        foreach ($names as $key => $name) {
            $step = $acted->get($key);
            DB::table('approval_request_steps')->insert([
                'approval_request_id' => $requestId, 'subject_type' => $type, 'subject_id' => $record->id, 'round' => $round,
                'approval_flow_step_id' => $steps->get($key)?->id, 'sort' => ++$sort, 'name' => $steps->get($key)?->name ?? $name,
                'reached_at' => $step !== null || $waitsAt === $key ? ($reachedAt ?? $request?->requested_at ?? $step?->acted_at ?? $now) : null,
                'created_at' => $now, 'updated_at' => $now,
            ] + ($step ? [
                'outcome' => $step->outcome === 'done' ? 'approved' : 'returned', 'decided_by_id' => $step->user_id, 'decided_by_name' => mb_substr($step->by_name, 0, 100),
                'capacity' => $this->roles->get($step->user_id) === 'super_admin' ? 'super_admin' : 'approver', 'note' => $this->note($step->comment), 'decided_at' => $step->acted_at,
            ] : []));
            $reachedAt = $step?->outcome === 'done' ? $step->acted_at : null;
        }

        $waiting = isset($names[$waitsAt]) ? $steps->get($waitsAt) : null;
        if ($requestId && $waiting?->approver_id) {
            $this->tell($waiting, $type, $record, $requestId, $now);
        }
    }

    /**
     * The request of a round of $record as it stands now, made if there was none: asked for by who sent it, or who did its
     * first step in that round. Null when no one is known: its steps are kept without one.
     */
    private function request(string $type, string $flowType, object $record, int $round, ?object $first, ?string $sentAt, ?object $request, ?string $status, ?object $end, Carbon $now): ?int
    {
        $decision = ['status' => $status] + ($end ? [
            'decided_by' => $end->user_id, 'decided_by_name' => $end->by_name, 'decided_at' => $end->acted_at, 'decision_note' => $this->note($end->comment),
        ] : []);

        if ($request) {
            DB::table('approval_requests')->where('id', $request->id)->update($decision);

            return $request->id;
        }

        $sender = ($round === (int) $record->approval_round ? $record->sent_by_id : null) ?? $record->requested_user_id ?? null;
        $sender ??= $type === 'payment_request' ? null : $first?->user_id;
        // Approved with nothing on record of who approved it, or cancelled: there is no decision to show
        if ($status === null || $sender === null) {
            return null;
        }

        return DB::table('approval_requests')->insertGetId($decision + [
            'subject_type' => $type, 'subject_id' => $record->id, 'flow_type' => $flowType, 'round' => $round,
            'requested_by' => $sender, 'requested_by_name' => DB::table('users')->where('id', $sender)->value('name'),
            'requested_at' => $sentAt ?? $first?->acted_at ?? $record->updated_at ?? $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /**
     * The status $record has now, with who ticked Processed in its last round. A renewal that waited to be processed is a
     * draft (FOMEMA started, if a worker was registered on it), and so is one in approval with no request, as no one is
     * known to have sent it. A payment request like that is one to send again.
     *
     * @param  ?object  $processed  the last round's step
     * @return bool whether it is a renewal to process again
     */
    private function settle(string $type, object $record, ?object $processed): bool
    {
        $table = self::SUBJECTS[$type]['table'];
        $renewal = self::SUBJECTS[$type]['processed'];
        $waits = $record->status === 'in_approval' && $record->approval_step !== null
            && DB::table('approval_requests')->where('subject_type', $type)->where('subject_id', $record->id)->where('status', 'pending')->doesntExist();
        $changes = ['approval_step' => null];

        if ($waits) {
            $changes['status'] = $type === 'outsource_renewal' && DB::table('outsource_renewal_workers')->where('outsource_renewal_id', $record->id)->whereNotNull('fomema_registered_at')->exists() ? 'fomema' : 'draft';
        } elseif ($renewal && $processed?->outcome === 'done' && $record->processed_at === null && ! in_array($record->status, ['draft', 'fomema'], true)) {
            $changes += ['processed_at' => $processed->acted_at, 'processed_by_id' => $processed->user_id, 'processed_by' => $processed->by_name];
        }

        DB::table($table)->where('id', $record->id)->update($changes);

        return $waits && $renewal;
    }

    /** The approver of $step has the request waiting for them: in their notifications, as when one reaches them. */
    private function tell(object $step, string $type, object $record, int $requestId, Carbon $now): void
    {
        if ($this->aboutRequest($requestId)->where('type', 'App\Notifications\ApprovalRequested')->where('notifiable_id', $step->approver_id)->exists()) {
            return;
        }

        $by = DB::table('approval_requests')->where('id', $requestId)->value('requested_by_name');
        $count = $type === 'payment_request' ? $record->workers_count : DB::table(['permit_renewal' => 'permit_renewal_workers', 'outsource_renewal' => 'outsource_renewal_workers'][$type])
            ->where(self::SUBJECTS[$type]['column'], $record->id)->when($type === 'outsource_renewal', fn ($workers) => $workers->whereNull('outcome'))->count();
        [$name, $summary] = match ($type) {
            'permit_renewal' => ["PLKS renewal {$record->workorder_no}", "{$count} work ".Str::plural('permit', $count).' to renew for '.DB::table('contractors')->where('id', $record->contractor_id)->value('name').", workorder {$record->workorder_no}."],
            'outsource_renewal' => ["Outsource renewal {$record->workorder_no}", "{$count} outsource work ".Str::plural('permit', $count)." to renew, {$record->nationality}".($record->arrival_batch_no ? ", Batch {$record->arrival_batch_no}" : '').", workorder {$record->workorder_no}."],
            'payment_request' => ["Payment request {$record->reference_no}", self::PURPOSES[$record->purpose].' payment of RM '.number_format((float) $record->total_amount, 2)." for {$count} outsource ".Str::plural('worker', $count)
                .', outsource renewal '.DB::table('outsource_renewals')->where('id', $record->outsource_renewal_id)->value('workorder_no').'.'],
        };

        $this->notify($step->approver_id, 'App\Notifications\ApprovalRequested', [
            'kind' => 'approval', 'approval_request_id' => $requestId, 'icon' => $type === 'payment_request' ? 'banknote' : 'repeat-2', 'color' => 'amber',
            'title' => "{$name} needs your approval", 'text' => "{$summary} Requested by {$by}. Your step: {$step->name}.",
        ], $now);
    }

    /**
     * Those who tick Processed hear once which renewals wait for it, as they were in approval until now.
     *
     * @param  array<string, list<string>>  $toProcess  workorder numbers, by subject type
     */
    private function tellProcessors(array $toProcess, Carbon $now): void
    {
        $names = fn (array $numbers): string => implode(', ', array_slice($numbers, 0, 5)).(count($numbers) > 5 ? ' and '.(count($numbers) - 5).' more' : '');
        $kinds = ['permit_renewal' => ['renewal.processed', 'PLKS renewals to process', '/renewals'], 'outsource_renewal' => ['outsource.processed', 'Outsource renewals to process', '/outsource-renewals']];
        $users = [];

        foreach ($toProcess as $type => $numbers) {
            [$list, $line, $url] = $kinds[$type];
            $members = DB::table('status_list_members as m')->join('users as u', 'u.id', '=', 'm.user_id')->whereNull('u.deactivated_at')->where('m.list_key', $list)->pluck('u.id');
            foreach ($members as $userId) {
                $users[$userId]['lines'][] = "{$line} (drafts again): {$names($numbers)}.";
                $users[$userId]['url'] ??= $url;
            }
        }

        foreach ($users as $userId => $about) {
            $this->notify($userId, 'App\Notifications\SystemAlert', [
                'kind' => 'alert', 'key' => 'renewals-processed-before-approval', 'icon' => 'triangle-exclamation-point', 'color' => 'amber',
                'title' => 'Renewals are processed before their approval now',
                'text' => 'Ticking Processed on a renewal sends it to its approvers. '.implode(' ', $about['lines']), 'url' => $about['url'], 'action' => 'Open Renewal',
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

    /** The notifications about a request, whatever comes after its id. */
    private function aboutRequest(int $id): Builder
    {
        return DB::table('notifications')->where(fn ($query) => $query->where('data', 'like', "%\"approval_request_id\":{$id},%")->orWhere('data', 'like', "%\"approval_request_id\":{$id}}%"));
    }

    /**
     * A step of a round done, unless it is there already (down()).
     *
     * @param  array{steps: string, column: string}  $subject
     */
    private function record(array $subject, int $id, int $round, string $step, string $outcome, ?int $userId, ?string $by, ?string $comment, ?string $at, Carbon $now): void
    {
        $key = [$subject['column'] => $id, 'round' => $round, 'step' => $step];

        if (DB::table($subject['steps'])->where($key)->doesntExist()) {
            DB::table($subject['steps'])->insert($key + ['outcome' => $outcome, 'user_id' => $userId, 'by_name' => (string) $by, 'comment' => $comment, 'acted_at' => $at ?? $now, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /** The approval type of $record, by its setup (approval_flows): a payment request's is by what it is for. */
    private function flowType(string $type, object $record): string
    {
        return $type === 'payment_request' ? "payment_{$record->purpose}" : $type;
    }

    private function note(?string $note): ?string
    {
        return $note === null ? null : mb_substr($note, 0, 500);
    }
};
