<?php

namespace Database\Factories;

use App\Models\Receipt;
use App\Support\ReceiptFees;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A receipt from a payer who is no contractor, for others; paying() gives it fees and their totals.
 *
 * @extends Factory<Receipt>
 */
class ReceiptFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'number' => fn (): int => (int) Receipt::max('number') + 1,
            'region' => 'KL',
            'receipt_no' => fn (array $receipt): string => sprintf('OR%06d-%s', $receipt['number'], $receipt['region']),
            'payment_type' => 'others',
            'received_on' => today(),
            'received_from' => fake()->company(),
            'paid_by' => 'online_transfer',
            'amount' => 180,
            'sst' => 0,
            'sst_percent' => 8,
            'total' => 180,
            'created_by_name' => 'Chong Mei Ling',
        ];
    }

    /**
     * With these fees.
     *
     * @param  array<string, array{0: float|int, 1?: float|int}>  $fees  each fee's amount and SST
     */
    public function paying(array $fees): static
    {
        $lines = array_map(fn (array $fee): array => ['amount' => ReceiptFees::rm(ReceiptFees::sen($fee[0])), 'sst' => ReceiptFees::rm(ReceiptFees::sen($fee[1] ?? 0))], $fees);

        return $this->state(fn (array $receipt): array => Receipt::totals($lines, $receipt['discount'] ?? 0))
            ->afterCreating(fn (Receipt $receipt) => $receipt->lines()->createMany(collect($lines)->map(fn (array $line, string $fee): array => ['fee' => $fee] + $line)->values()->all()));
    }

    public function cancelled(string $reason = 'Issued twice'): static
    {
        return $this->state(['cancelled_at' => now(), 'cancelled_by' => 'Chong Mei Ling', 'cancel_reason' => $reason]);
    }
}
