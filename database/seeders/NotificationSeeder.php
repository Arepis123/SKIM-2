<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\ApprovalFlow;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\SpecialPassApplication;
use App\Models\User;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Notifications\SystemAlert;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Approval requests behind the sample leave, special pass and local transfer records, and the
 * notifications they sent: each step's to its approver, decisions back to staff. Local transfers are verified by HOU
 * Operation first; the newest still wait for them. Then today's alerts and
 * two messages from SKIM. Redzuan sends about half the requests, so their bell has decisions to show. One waiting
 * request of each kind is returned for correction today: a draft, to put right and send again.
 */
class NotificationSeeder extends Seeder
{
    private const REJECT_NOTES = [
        'leave' => ['The contractor needs the worker on site until the project handover.', 'The worker has a court date in Malaysia during these dates.'],
        'special_pass' => ['Supporting documents are incomplete. Resubmit with the police report.', 'The workers should be repatriated instead.'],
        'local_transfer' => ["The receiving contractor's quota is full.", 'The receiving contractor is suspended.'],
    ];

    private const RETURN_NOTES = [
        'leave' => 'Please attach the flight ticket.',
        'special_pass' => 'The reason is not clear. Say why the workers need more time.',
        'local_transfer' => 'Leave out the workers whose permits expire this month.',
    ];

    private User $management;

    /** @var array<int, User> */
    private array $staff;

    private User $redzuan;

    /** The real time: Carbon's test clock is moved to each request while its notifications are sent. */
    private Carbon $now;

    public function run(): void
    {
        mt_srand(712);
        $this->now = now();
        DB::table('notifications')->delete();
        ApprovalRequestStep::query()->delete();
        ApprovalRequest::query()->delete();

        $this->redzuan = User::where('email', 'test@example.com')->firstOrFail();
        $this->management = User::approvers()->orderBy('id')->firstOrFail();
        $this->staff = User::where('role', User::ROLE_STAFF)->orderBy('id')->get()->all();

        $this->leave();
        $this->specialPasses();
        $this->localTransfers();

        $this->returned();

        Carbon::setTestNow();
        Artisan::call('skim:alerts');
        $this->messages();
    }

    /** Redzuan about half the time, otherwise another officer. */
    private function requester(): User
    {
        return mt_rand(0, 1) || ! $this->staff ? $this->redzuan : $this->staff[array_rand($this->staff)];
    }

    private function leave(): void
    {
        foreach (LeaveApplication::orderBy('applied_at')->get() as $leave) {
            $by = $this->requester();
            $leave->update(['applied_by' => $by->name]);

            $status = $leave->status === 'cancelled' ? 'withdrawn' : $leave->status;
            $decidedAt = $status === 'pending' ? null : ($leave->decided_at ?? $leave->applied_at->copy()->addDay());
            // Some sample leave was applied for and decided in the same moment: Management took a few hours.
            if ($decidedAt && $leave->applied_at->diffInHours($decidedAt) < 2) {
                $leave->update(['applied_at' => $decidedAt->copy()->subHours(mt_rand(3, 30))]);
            }
            if (in_array($status, ['approved', 'rejected'], true)) {
                $leave->update(['decided_by' => $this->management->name, 'decided_at' => $decidedAt]);
            }

            $this->request($leave, $by, $leave->applied_at, $status, $decidedAt, $leave->status === 'cancelled' ? null : $leave->decision_note);
        }
    }

    /**
     * The CEO approves in SKIM, which issues the passes that day: an application approved on its approval date. Newer
     * ones are still waiting for the CEO (the last 2 days), or were approved since, and now and then rejected.
     */
    private function specialPasses(): void
    {
        foreach (SpecialPassApplication::orderBy('applied_at')->orderBy('id')->get() as $application) {
            $by = $this->requester();
            $requestedAt = $application->applied_at->copy()->setTime(mt_rand(9, 16), mt_rand(0, 59));

            [$status, $decidedAt] = match (true) {
                $application->approved_at !== null => ['approved', $application->approved_at->copy()->setTime(mt_rand(9, 16), mt_rand(0, 59))->max($requestedAt->copy()->addHour())],
                $application->applied_at->gt(today()->subDays(2)) => ['pending', null],
                mt_rand(1, 6) === 1 => ['rejected', $requestedAt->copy()->addHours(mt_rand(4, 30))],
                default => ['approved', $requestedAt->copy()->addHours(mt_rand(4, 30))],
            };
            $decidedAt = $decidedAt?->min(now()->subHour());

            $application->update(['applied_by' => $by->name, 'approval_status' => $status]);
            if ($status === 'approved' && ! $application->approved_at) {
                $application->approve($decidedAt);
            }
            $this->request($application, $by, $requestedAt, $status, $decidedAt);
        }
    }

    private function localTransfers(): void
    {
        foreach (LocalTransfer::orderBy('submitted_at')->orderBy('id')->get() as $transfer) {
            $by = $this->requester();
            $requestedAt = $transfer->submitted_at->copy()->setTime(mt_rand(9, 16), mt_rand(0, 59));
            $transfer->update(['requested_by_id' => $by->id, 'requested_by_name' => $by->name, 'created_at' => $requestedAt]);

            // The newest requests still wait at their first step, HOU Operation's; the rest were verified a few hours after.
            $verifiedAt = $transfer->status === 'requested' && $transfer->submitted_at->gt(today()->subDays(3)) ? null
                : $requestedAt->copy()->addHours(mt_rand(1, 4))->min($this->now->copy()->subHours(2));
            $status = match ($transfer->status) {
                'requested' => 'pending',
                'rejected' => 'rejected',
                'cancelled' => 'withdrawn',
                default => 'approved',
            };
            $decidedAt = match ($status) {
                'pending' => null,
                'withdrawn' => $transfer->cancelled_at,
                default => $verifiedAt->copy()->addHours(mt_rand(3, 72))->min(now()->subHour()),
            };
            // Whoever asked for a transfer called it off.
            if ($status === 'withdrawn') {
                $transfer->update(['cancelled_by' => $by->name]);
            }

            $this->request($transfer, $by, $requestedAt, $status, $decidedAt, verifiedAt: $verifiedAt);
        }
    }

    /** The oldest request still waiting, of each kind with more than one, returned for correction by its approver. */
    private function returned(): void
    {
        foreach (self::RETURN_NOTES as $type => $note) {
            $waiting = ApprovalRequest::where('subject_type', $type)->where('status', 'pending')->orderBy('requested_at')->orderBy('id')->get();
            $request = $waiting->count() > 1 ? $waiting->first() : null;

            if ($request && $approver = $request->currentStep()?->approver()) {
                ActivityLog::withoutRecording(fn () => $request->returnForCorrection($approver, $note));
            }
        }
    }

    /**
     * The request's round of steps, as its kind's setup has them: any before the last approved at $verifiedAt (none yet:
     * it waits at the first), and the last, the CEO's, as the request was decided. The one it reached last.
     */
    private function steps(ApprovalRequest $request, ?Carbon $verifiedAt): ApprovalRequestStep
    {
        $setup = ApprovalFlow::ofType($request->flow_type)->steps;
        $reachedAt = $request->requested_at;
        $reached = null;

        foreach ($setup as $i => $flowStep) {
            $last = $i === $setup->count() - 1;
            $outcome = match (true) {
                $reachedAt === null => null,
                $last => in_array($request->status, ['approved', 'rejected'], true) ? $request->status : null,
                default => $verifiedAt ? 'approved' : null,
            };
            $by = $last ? $this->management : $flowStep->approver;
            $step = $request->steps()->create([
                'subject_type' => $request->subject_type, 'subject_id' => $request->subject_id, 'round' => $request->round,
                'approval_flow_step_id' => $flowStep->id, 'sort' => $i + 1, 'name' => $flowStep->name, 'reached_at' => $reachedAt,
                'outcome' => $outcome, 'decided_by_id' => $outcome ? $by?->id : null, 'decided_by_name' => $outcome ? $by?->name : null,
                'capacity' => $outcome ? 'approver' : null, 'note' => $outcome && $last ? $request->decision_note : null,
                'decided_at' => $outcome ? ($last ? $request->decided_at : $verifiedAt) : null,
            ]);
            $reached = $reachedAt ? $step : $reached;
            $reachedAt = $outcome === 'approved' ? $step->decided_at : null;
        }

        return $reached;
    }

    /**
     * The request, sent at $requestedAt and approved at the steps before the CEO's at $verifiedAt, if it has any, and
     * the notifications it sent at the time (only recent ones: older ones would have been cleared).
     */
    private function request($subject, User $by, Carbon $requestedAt, string $status, ?Carbon $decidedAt, ?string $note = null, ?Carbon $verifiedAt = null): void
    {
        $type = $subject->getMorphClass();
        if ($status === 'rejected' && ! $note) {
            $note = self::REJECT_NOTES[$type][mt_rand(0, 1)];
        }

        $request = ApprovalRequest::create([
            'subject_type' => $type,
            'subject_id' => $subject->id,
            'flow_type' => $subject->approvalFlowType(),
            'round' => 1,
            'requested_by' => $by->id,
            'requested_by_name' => $by->name,
            'requested_at' => $requestedAt,
            'status' => $status,
            'decided_by' => in_array($status, ['approved', 'rejected'], true) ? $this->management->id : null,
            'decided_by_name' => in_array($status, ['approved', 'rejected'], true) ? $this->management->name : null,
            'decided_at' => $decidedAt,
            'decision_note' => $status === 'withdrawn' ? null : $note,
        ]);
        $step = $this->steps($request, $verifiedAt);

        if ($step->reached_at->lt($this->now->copy()->subDays(21))) {
            return;
        }

        // To the approver of the step it reached, when it did: read once decided.
        if ($approver = $step->approver()) {
            Carbon::setTestNow($step->reached_at);
            $approver->notify(new ApprovalRequested($request, $step));
            if ($decidedAt) {
                $approver->unreadNotifications()->where('data->approval_request_id', $request->id)->update(['read_at' => $decidedAt]);
            }
        }

        // Back to staff when decided: the last two days still unread.
        if (in_array($status, ['approved', 'rejected'], true)) {
            Carbon::setTestNow($decidedAt);
            $by->notify(new ApprovalDecided($request));
            if ($decidedAt->lt($this->now->copy()->subDays(2))) {
                $by->unreadNotifications()->where('data->approval_request_id', $request->id)->update(['read_at' => $decidedAt->copy()->addHours(2)]);
            }
        }

        Carbon::setTestNow();
    }

    private function messages(): void
    {
        $send = function (Carbon $at, string $title, string $text, bool $read) {
            Carbon::setTestNow($at);
            foreach (User::all() as $user) {
                $user->notify(new SystemAlert(key: 'message:'.md5($title), title: $title, text: $text, kind: 'message'));
            }
            if ($read) {
                DB::table('notifications')->where('data', 'like', '%'.md5($title).'%')->update(['read_at' => $at->copy()->addHours(3)]);
            }
            Carbon::setTestNow();
        };

        $send(now()->subDays(6)->setTime(9, 15), 'Welcome to notifications',
            "Approval requests, the CEO's decisions, and alerts from SKIM now appear under the bell at the top of every page. Select View all notifications to see them in full.", true);
        $send(now()->subDay()->setTime(16, 40), 'Planned maintenance: Saturday 12 December, 10 pm to 2 am',
            'SKIM will be unavailable during this time while the servers are upgraded. Save your work before 10 pm. Applications made in the legacy system are not affected.', false);
    }
}
