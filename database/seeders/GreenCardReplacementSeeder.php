<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\GreenCardReplacement;
use App\Models\OutsourceRenewal;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\Worker;
use App\Support\StatusLists;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Demo green card replacements, one at each step: opened, its payment in approval, the money transferred, processed,
 * completed and cancelled, by the staff and approvers there are. Only on a database with none, so it can run on a demo
 * database in use: php artisan db:seed --class=GreenCardReplacementSeeder. Only for demo data: it makes them up.
 */
class GreenCardReplacementSeeder extends Seeder
{
    /** Each sample: why, how many days ago it was opened, the last step it is at, and staff's note. */
    private const SAMPLES = [
        ['lost', 34, 'completed', 'Police report SHAH ALAM/031877/26'],
        ['new_passport', 27, 'completed', null],
        ['lost', 16, 'cancelled', null],
        ['new_passport', 12, 'gc_processed', null],
        ['lost', 9, 'transferred', 'Police report KLANG/029140/26'],
        ['lost', 4, 'asked', null],
        ['new_passport', 1, 'open', null],
    ];

    public function run(): void
    {
        if (GreenCardReplacement::exists()) {
            $this->command?->info('There are green card replacements already: none added.');

            return;
        }

        $superAdmin = User::where('role', User::ROLE_SUPER_ADMIN)->orderBy('id')->first();
        $staff = User::where('role', User::ROLE_STAFF)->orderBy('id')->get()->first(fn (User $user) => $user->canEdit(GreenCardReplacement::MODULE)) ?? $superAdmin;
        // One worker of each contractor, in no renewal
        $workers = Worker::where('status', 'active')->whereHas('contractor')->whereNotNull('green_card_expires_at')->whereNotIn('id', OutsourceRenewal::workerIdsInOpenRenewals())
            ->with('contractor')->orderByDesc('id')->get()->unique('contractor_id')->take(count(self::SAMPLES))->values();
        if (! $staff || ! $superAdmin || $workers->count() < count(self::SAMPLES)) {
            $this->command?->warn('GreenCardReplacementSeeder needs staff, a Super Admin and '.count(self::SAMPLES).' contractors with an active worker in no renewal.');

            return;
        }

        try {
            ActivityLog::withoutRecording(function () use ($staff, $superAdmin, $workers) {
                foreach (self::SAMPLES as $i => [$reason, $daysAgo, $until, $note]) {
                    $this->replacement($staff, $superAdmin, $workers[$i], $reason, $daysAgo, $until, $note);
                }
            });
        } finally {
            Carbon::setTestNow();
        }

        // What was done days ago has been read
        DB::table('notifications')->whereNull('read_at')->where('created_at', '<', now()->subDays(5))
            ->whereIn('data->payment_request_id', PaymentRequest::where('kind', 'replacement')->where('status', 'paid')->pluck('id'))->update(['read_at' => DB::raw('created_at')]);

        $this->command?->info('Added '.count(self::SAMPLES).' green card replacements.');
    }

    private function replacement(User $staff, User $superAdmin, Worker $worker, string $reason, int $daysAgo, string $until, ?string $note): void
    {
        $at = now()->subDays($daysAgo)->setTime(10, 15);
        $goTo = function (int $days) use ($at): Carbon {
            Carbon::setTestNow($day = $at->copy()->addDays($days));

            return $day;
        };

        $replacement = GreenCardReplacement::openFor($staff, $worker->contractor, [$worker->id], $reason, $goTo(0),
            $reason === 'lost' ? sprintf('OR-L-%06d-%04d', mt_rand(100000, 999999), mt_rand(1000, 9999)) : null, $note)->sole();
        if ($until === 'cancelled') {
            $goTo(1);
            $replacement->cancel($staff, 'The worker found the card.');
        }
        if (in_array($until, ['open', 'cancelled'], true)) {
            Carbon::setTestNow();

            return;
        }

        $goTo(1);
        $request = PaymentRequest::askForGreenCards($staff, 'replacement', [$replacement->id], [$replacement->id => $replacement->fee()])->sole();
        if ($until !== 'asked') {
            $goTo(2);
            while ($approval = $request->fresh()->approvalRequest?->currentStep()) {
                if ($why = $request->fresh()->approvalRequest->approve($approval->flowStep?->approver ?? $superAdmin)) {
                    throw new LogicException("{$request->approvalName()}: {$why}");
                }
            }
            $request->refresh()->markPaid(StatusLists::members('payment.mark_paid')->first() ?? $superAdmin, $goTo(3), null);
        }

        if (in_array($until, ['gc_processed', 'completed'], true)) {
            $invoice = sprintf('PFHQP%s%07d', $at->format('ym'), mt_rand(1, 9999999));
            $replacement->refresh()->processGreenCard($staff, $goTo(4), $invoice);
            $request->files()->create(['file_name' => "Resit {$invoice}.pdf", 'size' => mt_rand(60, 400) * 1024,
                'path' => "payment-request-receipts/{$request->id}/sample.pdf", 'uploaded_by' => $staff->name, 'uploaded_by_id' => $staff->id]);
            $request->refresh()->proofAdded();
        }
        if ($until === 'completed') {
            $on = $goTo(6);
            $replacement->recordTp($staff, $on, $on->copy()->addYear());
        }
        Carbon::setTestNow();
    }
}
