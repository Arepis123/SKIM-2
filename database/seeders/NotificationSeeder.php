<?php

namespace Database\Seeders;

use App\Models\ApprovalRequest;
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
 * notifications they sent: requests to the CEO, decisions back to staff. Local transfers are verified by HOU
 * Operation first; the newest still wait for them. Then today's alerts and
 * two messages from SKIM. Redzuan sends about half the requests, so their bell has decisions to show.
 */
class NotificationSeeder extends Seeder
{
    private const REJECT_NOTES = [
        'leave' => ['The contractor needs the worker on site until the project handover.', 'Please attach the flight ticket and resubmit.'],
        'special_pass' => ['Supporting documents are incomplete. Resubmit with the police report.', 'The workers should be repatriated instead.'],
        'local_transfer' => ["The receiving contractor's quota is full.", 'The receiving contractor is suspended.'],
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
        ApprovalRequest::query()->delete();

        $this->redzuan = User::where('email', 'test@example.com')->firstOrFail();
        $this->management = User::approvers()->orderBy('id')->firstOrFail();
        $this->staff = User::where('role', User::ROLE_STAFF)->orderBy('id')->get()->all();

        $this->leave();
        $this->specialPasses();
        $this->localTransfers();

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
        $hou = User::inPosition('hou_operation', LocalTransfer::MODULE)->orderBy('id')->first();

        foreach (LocalTransfer::orderBy('submitted_at')->orderBy('id')->get() as $transfer) {
            $by = $this->requester();
            $requestedAt = $transfer->submitted_at->copy()->setTime(mt_rand(9, 16), mt_rand(0, 59));
            $transfer->update(['requested_by_id' => $by->id, 'created_at' => $requestedAt]);

            // The newest requests still wait for HOU Operation; the rest were verified a few hours after.
            if (! $hou || ($transfer->status === 'requested' && $transfer->submitted_at->gt(today()->subDays(3)))) {
                $transfer->update(['approval_step' => $transfer->status === 'requested' ? 'hou_verified' : null]);

                continue;
            }

            $requestedAt = $requestedAt->copy()->addHours(mt_rand(1, 4))->min($this->now->copy()->subHours(2));
            $transfer->update([
                'approval_step' => $transfer->status === 'requested' ? 'ceo_approved' : null,
                'hou_outcome' => 'verified', 'hou_user_id' => $hou->id, 'hou_by' => $hou->name, 'hou_at' => $requestedAt,
            ]);
            $status = match ($transfer->status) {
                'requested' => 'pending',
                'rejected' => 'rejected',
                'cancelled' => 'withdrawn',
                default => 'approved',
            };
            $decidedAt = match ($status) {
                'pending' => null,
                'withdrawn' => $transfer->cancelled_at,
                default => $requestedAt->copy()->addHours(mt_rand(3, 72))->min(now()->subHour()),
            };
            // Whoever asked for a transfer called it off.
            if ($status === 'withdrawn') {
                $transfer->update(['cancelled_by' => $by->name]);
            }

            $this->request($transfer, $by, $requestedAt, $status, $decidedAt);
        }
    }

    /** The request, and the notifications it sent at the time (only recent ones: older ones would have been cleared). */
    private function request($subject, User $by, Carbon $requestedAt, string $status, ?Carbon $decidedAt, ?string $note = null): void
    {
        $type = $subject->getMorphClass();
        if ($status === 'rejected' && ! $note) {
            $note = self::REJECT_NOTES[$type][mt_rand(0, 1)];
        }

        $request = ApprovalRequest::create([
            'subject_type' => $type,
            'subject_id' => $subject->id,
            'requested_by' => $by->id,
            'requested_at' => $requestedAt,
            'status' => $status,
            'decided_by' => in_array($status, ['approved', 'rejected'], true) ? $this->management->id : null,
            'decided_at' => $decidedAt,
            'decision_note' => $status === 'withdrawn' ? null : $note,
        ]);

        if ($requestedAt->lt($this->now->copy()->subDays(21))) {
            return;
        }

        // To the CEO when it was asked for: read once decided.
        Carbon::setTestNow($requestedAt);
        $this->management->notify(new ApprovalRequested($request));
        if ($decidedAt) {
            $this->management->unreadNotifications()->where('data->approval_request_id', $request->id)->update(['read_at' => $decidedAt]);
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
