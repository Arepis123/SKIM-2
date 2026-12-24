<?php

namespace App\Livewire\Concerns;

use App\Models\Receipt;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;

/**
 * The Finance key figures, shared by All receipts and the Finance dashboard (both show them in the stat strip,
 * finance/partials/stat-strip). By the receipts' dates, cancelled ones left out.
 */
trait ReceiptFigures
{
    /**
     * @return array{today: array{count: int, total: float}, month: array{count: int, total: float}, last_month: float, sst: float, cancelled: int}
     */
    #[Computed]
    public function stats(): array
    {
        $between = fn (Carbon $from, Carbon $to): object => Receipt::issued()->receivedBetween($from, $to)
            ->toBase()->selectRaw('count(*) as receipts, sum(total) as total, sum(sst) as sst')->first();
        $summed = fn (object $row): array => ['count' => (int) $row->receipts, 'total' => (float) $row->total];

        $month = $between(today()->startOfMonth(), today()->endOfMonth());
        $lastMonth = today()->startOfMonth()->subMonth();

        return [
            'today' => $summed($between(today(), today())),
            'month' => $summed($month),
            'last_month' => $summed($between($lastMonth, $lastMonth->copy()->endOfMonth()))['total'],
            'sst' => (float) $month->sst,
            'cancelled' => Receipt::whereNotNull('cancelled_at')->receivedBetween(today()->startOfMonth(), today()->endOfMonth())->count(),
        ];
    }
}
