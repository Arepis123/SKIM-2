<?php

namespace App\Models\Concerns;

use App\Models\ActivityLog;
use App\Models\PaymentAdviceLine;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Support\ReceiptFees;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a payment advice (PaymentAdvice) and the official receipt that follows it (Receipt) share: the payment type, the
 * workers it is for, and its fees (ReceiptFees), one line each (IsFeeLine), with what they come to. The model has the
 * columns number, payment_type, workers_count, country, amount, sst, sst_percent and total.
 */
trait CoversFees
{
    abstract public function lines(): HasMany;

    /**
     * As on the printed receipt: the amount before service tax, CLAB's service tax, and both less any discount. An
     * insurer's SST is in the amount (ReceiptFees::sstIsClabs).
     *
     * @param  array<string, array{amount: string, sst: string}>  $lines  by fee
     * @return array{amount: string, sst: string, total: string}
     */
    public static function totals(array $lines, string|float|int|null $discount = 0): array
    {
        [$amount, $sst] = [0, 0];
        foreach ($lines as $fee => $line) {
            $lineSst = ReceiptFees::sen($line['sst']);
            $clabs = ReceiptFees::sstIsClabs($fee);
            $amount += ReceiptFees::sen($line['amount']) + ($clabs ? 0 : $lineSst);
            $sst += $clabs ? $lineSst : 0;
        }

        return ['amount' => ReceiptFees::rm($amount), 'sst' => ReceiptFees::rm($sst), 'total' => ReceiptFees::rm($amount + $sst - ReceiptFees::sen($discount))];
    }

    /** One more than the last, whatever its region or type. */
    protected static function nextNumber(): int
    {
        return (int) self::query()->lockForUpdate()->orderByDesc('number')->value('number') + 1;
    }

    /** @param  array<string, array{amount: string, sst: string, description: ?string}>  $lines  by fee */
    protected function saveLines(array $lines): void
    {
        $this->lines()->whereNotIn('fee', array_keys($lines))->delete();

        foreach ($lines as $fee => $line) {
            $this->lines()->updateOrCreate(['fee' => $fee], $line);
        }

        $this->unsetRelation('lines');
    }

    /**
     * Saves its corrected details and fees. Each fee that changed goes in the Activity Logs.
     *
     * @param  array<string, mixed>  $details  with its new totals
     * @param  array<string, array{amount: string, sst: string, description: ?string}>  $lines
     */
    protected function saveCorrection(array $details, array $lines): void
    {
        $fees = fn (): array => $this->lines()->get()->mapWithKeys(fn ($line): array => [ReceiptFees::fullLabel($line->fee) => $line->summary()])->all();

        $was = $fees();
        $this->update($details);
        $this->saveLines($lines);
        $is = $fees();

        ActivityLog::recordFieldChanges($this, collect($was + $is)->map(fn (string $line, string $fee): array => [$was[$fee] ?? null, $is[$fee] ?? null])->all());
    }

    // ----- Shown -----

    public function typeLabel(): string
    {
        return Receipt::TYPES[$this->payment_type]['label'] ?? $this->payment_type;
    }

    /** "3 workers from Myanmar", or null for one that isn't for workers. */
    public function workersLabel(): ?string
    {
        return $this->workers_count
            ? number_format($this->workers_count).' '.str('worker')->plural($this->workers_count).($this->country ? " from {$this->country}" : '')
            : null;
    }

    /**
     * Its fees under whom each is paid to, in the order of legacy's form.
     *
     * @return list<array{payee: string, lines: list<ReceiptLine|PaymentAdviceLine>}>
     */
    public function linesByPayee(): array
    {
        $order = array_flip(array_keys(ReceiptFees::all()));

        return $this->lines->sortBy(fn ($line): int => $order[$line->fee] ?? PHP_INT_MAX)
            ->groupBy(fn ($line): string => $line->payee())
            ->map(fn ($lines, string $payee): array => ['payee' => $payee, 'lines' => $lines->values()->all()])
            ->values()->all();
    }

    /** What CLAB's service tax is charged on; the rest of the amount is at 0%. */
    public function taxedAmount(): string
    {
        return ReceiptFees::rm($this->lines->filter(fn ($line): bool => ReceiptFees::sstIsClabs($line->fee) && (float) $line->sst > 0)
            ->sum(fn ($line): int => ReceiptFees::sen($line->amount)));
    }

    /** Its service tax rate: "8", or "8.5". */
    public function sstRate(): string
    {
        return (string) (float) $this->sst_percent;
    }

    /** What each worker's share of this many sen is, in RM, or null when there are no workers or it doesn't divide to the sen. */
    protected function unitPrice(int $sen): ?string
    {
        return $this->workers_count && $sen % $this->workers_count === 0 ? ReceiptFees::rm(intdiv($sen, $this->workers_count)) : null;
    }
}
