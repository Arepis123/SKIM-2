<?php

namespace Database\Seeders;

use App\Models\Contractor;
use App\Models\PaymentAdvice;
use App\Models\Receipt;
use App\Models\User;
use App\Support\PhoneNumber;
use App\Support\ReceiptFees;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Demo payment advices: one for each of the latest demo receipts for a renewal or VDR (ReceiptSeeder), paid with it, then
 * some still waiting for payment, one of them late, and one withdrawn. Only on a database with none, so it can run on a
 * demo database in use: php artisan db:seed --class=PaymentAdviceSeeder. Only for demo data: it makes advices up.
 */
class PaymentAdviceSeeder extends Seeder
{
    use WithoutModelEvents;

    private ReceiptFees $fees;

    private ?User $finance;

    public function run(): void
    {
        if (PaymentAdvice::exists()) {
            $this->command?->info('There are payment advices already: none added.');

            return;
        }

        $this->fees = ReceiptFees::current();
        $this->finance = User::where('email', 'chong.meiling@example.com')->first();

        $paid = Receipt::issued()->with('contractor', 'lines')->whereIn('payment_type', ['renewal_permit', 'vdr_outsource', 'vdr_case'])->where('payment_ref', 'like', 'DEMO%')->whereNotNull('contractor_id')
            ->latest('received_on')->latest('number')->limit(12)->get()
            ->map(fn (Receipt $receipt): array => [
                'type' => $receipt->payment_type, 'contractor' => $receipt->contractor, 'on' => $receipt->received_on->copy()->subDays(3), 'workers' => $receipt->workers_count,
                'country' => $receipt->country, 'lines' => $receipt->lines->mapWithKeys(fn ($line): array => [$line->fee => $line->only(['amount', 'sst', 'description'])])->all(), 'receipt' => $receipt,
            ]);

        $plans = [
            ['renewal_permit', 41, 4, 'Bangladesh'], ['renewal_permit', 19, 2, 'Myanmar'], ['vdr_case', 15, 10, 'Indonesia'], ['renewal_permit', 9, 1, 'Nepal', 'The worker is going home, so no renewal'],
            ['special_pass', 6, 3, 'Myanmar'], ['vdr_outsource', 4, 6, 'Bangladesh'], ['renewal_permit', 2, 5, 'Indonesia'], ['cancel_permit', 0, 1, 'Myanmar'],
        ];
        $unpaid = Contractor::where('status', 'active')->orderByDesc('id')->limit(count($plans))->get()->map(fn (Contractor $contractor, int $i): array => [
            'type' => $plans[$i][0], 'contractor' => $contractor, 'on' => today()->subDays($plans[$i][1]), 'workers' => $plans[$i][2], 'country' => $plans[$i][3], 'withdrawn' => $plans[$i][4] ?? null,
        ]);

        // In the order of their dates, so their numbers are too
        foreach ($paid->toBase()->concat($unpaid)->sortBy('on') as $plan) {
            $advice = $this->advice($plan['type'], $plan['contractor'], $plan['on'], $plan['workers'], $plan['country'], $plan['lines'] ?? null);

            if (isset($plan['receipt'])) {
                $plan['receipt']->update(['payment_advice_id' => $advice->id]);
            } elseif ($plan['withdrawn']) {
                $advice->update(['withdrawn_at' => $advice->issued_on->copy()->addDay()->setTime(15, 5), 'withdrawn_by' => 'Chong Mei Ling', 'withdraw_reason' => $plan['withdrawn']]);
            }
        }

        $this->command?->info('Added '.PaymentAdvice::count().' payment advices.');
    }

    /** @param  ?array<string, array{amount: string, sst: string, description?: ?string}>  $lines  its fees, or the type's usual ones */
    private function advice(string $type, Contractor $contractor, Carbon $on, ?int $workers, ?string $country, ?array $lines = null): PaymentAdvice
    {
        $lines ??= collect(Receipt::usualFees($type, $country))->mapWithKeys(fn (string $fee): array => [$fee => $this->fees->suggest($fee, $workers, $country)])->filter()->all();
        $number = (int) PaymentAdvice::max('number') + 1;
        $phone = PhoneNumber::international($contractor->phone);

        $advice = PaymentAdvice::create([
            'number' => $number, 'advice_no' => PaymentAdvice::adviceNo($type, $number), 'payment_type' => $type, 'issued_on' => $on->toDateString(),
            'contractor_id' => $contractor->id, 'issued_to' => $contractor->name, 'attention' => $contractor->pic_name,
            'phone' => preg_match(PhoneNumber::INTERNATIONAL, $phone) ? $phone : null, 'address' => implode("\n", $contractor->hqAddressLines()) ?: null,
            'workers_count' => $workers, 'country' => $country, 'sst_percent' => $this->fees->rate('sst_percent'),
            'created_by_id' => $this->finance?->id, 'created_by_name' => $this->finance->name ?? 'Chong Mei Ling',
            'created_at' => $on->copy()->setTime(9, $number % 60), 'updated_at' => $on->copy()->setTime(9, $number % 60),
        ] + PaymentAdvice::totals($lines));
        $advice->lines()->createMany(collect($lines)->map(fn (array $line, string $fee): array => ['fee' => $fee] + $line)->values()->all());

        return $advice;
    }
}
