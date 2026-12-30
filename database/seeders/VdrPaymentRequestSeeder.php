<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Support\StatusLists;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Demo payment requests for the VDR batches there are: FOMEMA, the first PLKS and green cards, at different steps, by the
 * staff and approvers there are; the other batches still have theirs to request. Only on a database with none, so it can
 * run on a demo database in use: php artisan db:seed --class=VdrPaymentRequestSeeder. Only for demo data: it makes them up.
 */
class VdrPaymentRequestSeeder extends Seeder
{
    /** Each sample: what for, how many batches it is for, how many days ago it was asked for, and the last step it is at. */
    private const SAMPLES = [
        ['fomema', 1, 6, 'paid'],
        ['fomema', 1, 1, 'asked'],
        ['lanjutan', 1, 5, 'paid'],
        ['lanjutan', 1, 2, 'approved'],
        ['green_card', 2, 4, 'paid'],
        ['green_card', 1, 1, 'asked'],
    ];

    public function run(): void
    {
        if (PaymentRequest::inModule(VdrBatch::MODULE)->exists()) {
            $this->command?->info('There are VDR payment requests already: none added.');

            return;
        }

        $superAdmin = User::where('role', User::ROLE_SUPER_ADMIN)->orderBy('id')->first();
        $staff = User::where('role', User::ROLE_STAFF)->orderBy('id')->get()->first(fn (User $user) => $user->canEdit(VdrBatch::MODULE)) ?? $superAdmin;
        if (! $staff || ! $superAdmin) {
            $this->command?->warn('VdrPaymentRequestSeeder needs staff and a Super Admin.');

            return;
        }

        $added = 0;
        try {
            ActivityLog::withoutRecording(function () use ($staff, $superAdmin, &$added) {
                foreach (self::SAMPLES as [$purpose, $batches, $daysAgo, $until]) {
                    $added += (int) $this->paymentRequest($staff, $superAdmin, $purpose, $batches, $daysAgo, $until);
                }
            });
        } finally {
            Carbon::setTestNow();
        }

        $this->command?->info("Added {$added} VDR payment requests.");
    }

    /** One request, for the workers of the $batches that waited longest, as long as they waited for it by then. */
    private function paymentRequest(User $staff, User $superAdmin, string $purpose, int $batches, int $daysAgo, string $until): bool
    {
        $at = now()->subDays($daysAgo)->setTime(10, 40);
        $since = match ($purpose) {
            'fomema' => 'entry_date',
            'lanjutan' => 'jim_submitted_at',
            default => 'plks_printed_at',
        };
        $waiting = VdrBatchWorker::waitingToBePaidFor($purpose)->whereDate($since, '<=', $at->toDateString())->with('batch.workorder')->orderBy($since)->orderBy('id')->get()
            ->groupBy('vdr_batch_id')->take($batches)->flatten();
        if ($waiting->isEmpty()) {
            return false;
        }

        Carbon::setTestNow($at);
        $amounts = $purpose === 'lanjutan'
            ? $waiting->mapWithKeys(fn (VdrBatchWorker $worker) => [$worker->id => PaymentRequest::firstPermitAmount($worker->nationality, $worker->batch->workorder->isOutsource()) ?? 205])->all() : [];
        $request = PaymentRequest::askForVdr($staff, $purpose, $waiting->pluck('id')->all(), $amounts)->first();

        if ($until !== 'asked') {
            Carbon::setTestNow($at->copy()->addDay());
            while ($step = $request->fresh()->approvalRequest?->currentStep()) {
                if ($why = $request->fresh()->approvalRequest->approve($step->flowStep?->approver ?? $superAdmin)) {
                    throw new LogicException("{$request->approvalName()}: {$why}");
                }
            }
        }
        if ($until === 'paid') {
            $paidAt = $at->copy()->addDays(2);
            Carbon::setTestNow($paidAt);
            $request->refresh()->markPaid(StatusLists::members(PaymentRequest::paidList(VdrBatch::MODULE))->first() ?? $superAdmin, $paidAt->copy()->startOfDay(), null);
            // The money for green cards still has to be paid to CIDB: its notice waits
            if (! $request->isAdvance()) {
                DB::table('notifications')->whereNull('read_at')->where('data->payment_request_id', $request->id)->update(['read_at' => $paidAt]);
            }
        }
        Carbon::setTestNow();

        return true;
    }
}
