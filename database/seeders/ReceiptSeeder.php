<?php

namespace Database\Seeders;

use App\Models\Contractor;
use App\Models\PermitRenewal;
use App\Models\Receipt;
use App\Models\User;
use App\Models\VdrBatch;
use App\Support\ReceiptFees;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Demo receipts: one for each receipt no. keyed in on a demo PLKS renewal or VDR batch, and some of the other payment
 * types in the last weeks, with one issued twice and cancelled. Adds only those not there yet, so it can run on a
 * demo database in use: php artisan db:seed --class=ReceiptSeeder. Only for demo data: it makes receipts up.
 */
class ReceiptSeeder extends Seeder
{
    use WithoutModelEvents;

    private ReceiptFees $fees;

    private ?User $finance;

    public function run(): void
    {
        $this->fees = ReceiptFees::current();
        $this->finance = User::where('email', 'chong.meiling@example.com')->first();
        $before = Receipt::count();
        $others = $before === 0;

        PermitRenewal::with('contractor', 'workers')->whereNotNull('receipt_no')->orderBy('id')->get()
            ->each(fn (PermitRenewal $renewal) => $this->receipt($renewal->receipt_no, 'renewal_permit', $renewal->contractor, $renewal->submitted_at,
                $renewal->workers_count, $renewal->workers->first()?->nationality));

        VdrBatch::with('workorder.contractor')->withCount('workers')->whereNotNull('receipt_no')->orderBy('id')->get()
            ->each(fn (VdrBatch $batch) => $this->receipt($batch->receipt_no, $batch->workorder->isOutsource() ? 'vdr_outsource' : 'vdr_case', $batch->workorder->contractor, $batch->submitted_at, $batch->workers_count, $batch->country));

        if ($others) {
            $this->otherTypes();
        }

        $this->command?->info('Added '.(Receipt::count() - $before).' receipts.');
    }

    private function otherTypes(): void
    {
        $contractors = Contractor::where('status', 'active')->orderBy('id')->limit(12)->get();
        if ($contractors->isEmpty()) {
            return;
        }

        $plans = [
            ['contractor_renewal', 25, null, null, ['contractor_renewal_2']], ['cancel_permit', 21, 2, 'Bangladesh', []], ['special_pass', 18, 4, 'Myanmar', ['special_pass_processing']],
            ['local_transfer', 16, 5, 'Nepal', []], ['fomema', 14, 6, 'Indonesia', []], ['sicw', 11, 8, null, []], ['sicw_renewal', 9, 3, null, []],
            ['green_card', 8, 2, null, []], ['contractor_registration', 6, null, null, ['contractor_registration_1']], ['local_transfer', 4, 2, 'Bangladesh', []], ['transfer_endorsement', 3, 2, 'Bangladesh', []],
            ['fomema', 2, 3, 'Myanmar', []], ['cancel_permit', 1, 1, 'Indonesia', []], ['fomema', 0, 4, 'Bangladesh', []], ['contractor_renewal', 0, null, null, ['contractor_renewal_1']],
        ];

        foreach ($plans as $i => [$type, $daysAgo, $workers, $country, $more]) {
            $contractor = $contractors[$i % $contractors->count()];
            $receipt = $this->receipt(null, $type, $contractor, today()->subDays($daysAgo), $workers, $country, $more);

            // Issued twice by mistake, as most cancelled receipts in legacy were
            if ($type === 'sicw' && $receipt) {
                $this->receipt(null, $type, $contractor, today()->subDays($daysAgo), $workers, $country, $more)
                    ?->update(['cancelled_at' => $receipt->received_on->copy()->setTime(16, 20), 'cancelled_by' => 'Chong Mei Ling', 'cancel_reason' => 'Issued twice for the same payment']);
            }
        }
    }

    /**
     * With the type's usual fees ($more: others too), or null for a number already there or not an official receipt's
     * (e-CLAB's are the payment's reference).
     *
     * @param  list<string>  $more
     */
    private function receipt(?string $receiptNo, string $type, Contractor $contractor, Carbon $on, ?int $workers, ?string $country, array $more = []): ?Receipt
    {
        $number = (int) Receipt::max('number') + 1;
        if ($receiptNo !== null) {
            if (! preg_match('/^OR(\d{6})-'.Receipt::REGION.'$/', $receiptNo, $parts) || Receipt::where('receipt_no', $receiptNo)->exists()) {
                return null;
            }
            $number = (int) $parts[1];
        }

        $lines = [];
        foreach ([...Receipt::usualFees($type, $country), ...$more] as $fee) {
            if ($amounts = $this->fees->suggest($fee, $workers, $country)) {
                $lines[$fee] = $amounts;
            }
        }
        if ($lines === []) {
            return null;
        }

        $receipt = Receipt::create([
            'number' => $number, 'receipt_no' => $receiptNo ?? sprintf('OR%06d-%s', $number, Receipt::REGION), 'region' => Receipt::REGION,
            'payment_type' => $type, 'received_on' => $on->toDateString(), 'contractor_id' => $contractor->id, 'received_from' => $contractor->name,
            'address' => implode("\n", $contractor->hqAddressLines()) ?: null, 'workers_count' => $workers, 'country' => $country,
            'paid_by' => ['online_transfer', 'online_transfer', 'online_transfer', 'credit_card', 'debit_card', 'cdm'][$number % 6],
            'payment_ref' => 'DEMO'.str_pad((string) ($number * 7), 8, '0', STR_PAD_LEFT), 'paid_on' => $on->toDateString(),
            'sst_percent' => $this->fees->rate('sst_percent'), 'created_by_id' => $this->finance?->id, 'created_by_name' => $this->finance->name ?? 'Chong Mei Ling',
            'created_at' => $on->copy()->setTime(10, $number % 60), 'updated_at' => $on->copy()->setTime(10, $number % 60),
        ] + Receipt::totals($lines, 0));
        $receipt->lines()->createMany(collect($lines)->map(fn (array $line, string $fee): array => ['fee' => $fee] + $line)->values()->all());

        return $receipt;
    }
}
