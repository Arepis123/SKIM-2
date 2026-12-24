<?php

namespace Database\Factories;

use App\Models\PaymentAdvice;
use App\Support\ReceiptFees;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * An advice of RM 180 to a payer who is no contractor, waiting for payment; asking() gives it fees and their totals.
 *
 * @extends Factory<PaymentAdvice>
 */
class PaymentAdviceFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): int => (int) PaymentAdvice::max('number') + 1,
            'payment_type' => 'renewal_permit',
            'advice_no' => fn (array $advice): string => PaymentAdvice::adviceNo($advice['payment_type'], $advice['number']),
            'issued_on' => today(),
            'issued_to' => fake()->company(),
            'amount' => 180,
            'sst' => 0,
            'sst_percent' => 8,
            'total' => 180,
            'created_by_name' => 'Chong Mei Ling',
        ];
    }

    /**
     * For these fees.
     *
     * @param  array<string, array{0: float|int, 1?: float|int}>  $fees  each fee's amount and SST
     */
    public function asking(array $fees): static
    {
        $lines = array_map(fn (array $fee): array => ['amount' => ReceiptFees::rm(ReceiptFees::sen($fee[0])), 'sst' => ReceiptFees::rm(ReceiptFees::sen($fee[1] ?? 0))], $fees);

        return $this->state(PaymentAdvice::totals($lines))
            ->afterCreating(fn (PaymentAdvice $advice) => $advice->lines()->createMany(collect($lines)->map(fn (array $line, string $fee): array => ['fee' => $fee] + $line)->values()->all()));
    }

    public function withdrawn(string $reason = 'No longer renewing'): static
    {
        return $this->state(['withdrawn_at' => now(), 'withdrawn_by' => 'Chong Mei Ling', 'withdraw_reason' => $reason]);
    }
}
