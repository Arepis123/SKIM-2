<?php

namespace App\Livewire\Finance;

use App\Livewire\Concerns\ReceiptFigures;
use App\Models\Receipt;
use App\Models\ReceiptLine;
use App\Support\ReceiptFees;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Finance > Dashboard: the module on one screen. The key figures, what was received each month, and what the last 30
 * days' receipts were for and whom their fees are paid to. The figures and types link to All receipts, already
 * filtered. Cancelled receipts count nowhere.
 */
#[Layout('layouts.app')]
#[Title('Finance Dashboard')]
class Dashboard extends Component
{
    use ReceiptFigures;

    /** Days the two breakdowns look back, today included. */
    public const DAYS = 30;

    /** @return list<array{month: string, total: float, receipts: int}> received each month, the last 12 months */
    #[Computed]
    public function monthlyTotals(): array
    {
        $start = today()->startOfMonth()->subMonths(11);
        $months = [];
        for ($month = $start->copy(); $month->lte(today()); $month->addMonth()) {
            $months[$month->format('Y-m')] = ['month' => $month->toDateString(), 'total' => 0.0, 'receipts' => 0];
        }

        // Summed per day in the database: at most a row a day
        Receipt::issued()->receivedBetween($start, today())
            ->selectRaw('received_on, sum(total) as total, count(*) as receipts')->groupBy('received_on')
            ->toBase()->get()
            ->each(function (object $day) use (&$months): void {
                $row = &$months[substr($day->received_on, 0, 7)];
                $row['total'] = round($row['total'] + (float) $day->total, 2);
                $row['receipts'] += (int) $day->receipts;
            });

        return array_values($months);
    }

    /** @return list<array{label: string, count: float, text: string, url: string}> received for each payment type, the most first */
    #[Computed]
    public function byType(): array
    {
        return Receipt::issued()->receivedBetween($this->since())
            ->selectRaw('payment_type, sum(total) as total')->groupBy('payment_type')->orderByDesc('total')
            ->toBase()->get()
            ->map(fn (object $row): array => [
                'label' => Receipt::TYPES[$row->payment_type]['label'] ?? $row->payment_type,
                'count' => (float) $row->total,
                'text' => 'RM '.number_format((float) $row->total, 2),
                'url' => route('finance.receipts.index', ['type' => $row->payment_type, 'status' => 'issued', 'from' => $this->since()->toDateString()]),
            ])->all();
    }

    /** @return list<array{label: string, count: float, text: string}> the fees received for each payee, with SST, the most first */
    #[Computed]
    public function byPayee(): array
    {
        return ReceiptLine::query()->join('receipts', 'receipts.id', '=', 'receipt_lines.receipt_id')
            ->whereNull('receipts.cancelled_at')->where('receipts.received_on', '>=', $this->since()->toDateString())
            ->selectRaw('receipt_lines.fee, sum(receipt_lines.amount + receipt_lines.sst) as total')->groupBy('receipt_lines.fee')
            ->toBase()->get()
            ->groupBy(fn (object $row): string => ReceiptFees::payeeLabel($row->fee))
            ->map(fn ($fees, string $payee): array => ['label' => $payee, 'count' => (float) $fees->sum('total'), 'text' => 'RM '.number_format((float) $fees->sum('total'), 2)])
            ->sortByDesc('count')->values()->all();
    }

    private function since(): Carbon
    {
        return today()->subDays(self::DAYS - 1);
    }

    public function render(): View
    {
        return view('livewire.finance.dashboard');
    }
}
