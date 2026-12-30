<?php

namespace App\Support\Lists;

use App\Models\Contractor;
use App\Models\PaymentAdvice;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Finance > Payment Advices (ListDefinition). Withdrawn ones stay in the list, marked: their numbers were used. */
class PaymentAdviceList extends ListDefinition
{
    public const KEY = 'payment-advices';

    public const TITLE = 'Payment advices';

    public const NOUN = 'payment advice';

    public const NOUN_PLURAL = 'payment advices';

    public const MODULE = 'finance';

    public const ROUTE = 'finance.advices.index';

    public const MODEL = PaymentAdvice::class;

    public const ID = 'payment_advices.id';

    public const FIRST = 'P.A. no.';

    /** By number, not advice_no: the type in its middle would sort apart. */
    public const SORTABLE = [
        'advice_no' => 'payment_advices.number', 'issued_on' => 'payment_advices.issued_on', 'issued_to' => 'payment_advices.issued_to',
        'workers_count' => 'payment_advices.workers_count', 'amount' => 'payment_advices.amount', 'sst' => 'payment_advices.sst', 'total' => 'payment_advices.total',
    ];

    public const COLUMNS = [
        'issued_on' => 'Date',
        'issued_to' => 'Issued to',
        'clab_id' => 'CLAB ID',
        'attention' => 'Attention',
        'phone' => 'Phone',
        'payment_type' => 'Payment type',
        'workers_count' => 'Workers',
        'country' => 'Country',
        'amount' => 'Amount (RM)',
        'sst' => 'SST (RM)',
        'total' => 'Total (RM)',
        'status' => 'Status',
        'receipt_no' => 'Receipt no.',
        'paid_on' => 'Receipt date',
        'withdraw_reason' => 'Withdrawn because',
        'remarks' => 'Remarks',
        'created_by' => 'Issued by',
    ];

    public const DEFAULT_COLUMNS = ['issued_on', 'issued_to', 'payment_type', 'workers_count', 'total', 'status', 'receipt_no', 'created_by'];

    public const NOTES = [
        'issued_on' => 'The advice\'s date',
        'amount' => 'Before service tax, as printed: insurance with the insurer\'s SST',
        'sst' => 'CLAB\'s own service tax',
        'receipt_no' => 'The receipt it was paid with',
    ];

    public const NUMERIC = ['workers_count', 'amount', 'sst', 'total'];

    /**
     * @param  array{search: string, type: string|list<string>, status: string, from: ?string, to: ?string, sortBy: string, sortDirection: string}  $filters
     */
    public static function query(array $filters, User $user): Builder
    {
        $column = self::SORTABLE[$filters['sortBy']] ?? 'payment_advices.issued_on';
        $direction = $filters['sortDirection'] === 'asc' ? 'asc' : 'desc';
        $search = trim($filters['search']);
        $term = '%'.$search.'%';

        return PaymentAdvice::query()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->where('payment_advices.advice_no', 'like', $term)
                ->orWhere('payment_advices.issued_to', 'like', $term)
                ->orWhereHas('receipt', fn (Builder $receipt) => $receipt->where('receipt_no', 'like', $term))
                ->orWhereIn('payment_advices.contractor_id', Contractor::includingClab()->select('id')
                    ->where(fn (Builder $contractor) => $contractor->where('clab_id', 'like', $term)->orWhere('name', 'like', $term)))))
            ->when(array_intersect((array) $filters['type'], array_keys(Receipt::TYPES)), fn (Builder $query, array $types) => $query->whereIn('payment_advices.payment_type', $types))
            ->withStatus($filters['status'])
            ->issuedBetween(ReceiptList::day($filters['from']), ReceiptList::day($filters['to']))
            ->orderBy($column, $direction)
            ->orderBy('payment_advices.number', $column === 'payment_advices.issued_on' ? $direction : 'desc');
    }

    public static function relations(array $columns): array
    {
        return [
            ...(array_intersect(['clab_id', 'issued_to'], $columns) !== [] ? ['contractor:id,name,clab_id'] : []),
            'receipt:id,payment_advice_id,receipt_no,received_on',
        ];
    }

    /** @param  PaymentAdvice  $record */
    public static function first(Model $record): string
    {
        return $record->advice_no;
    }

    /** @param  PaymentAdvice  $advice */
    public static function value(Model $advice, string $column, string $dateFormat = 'Y-m-d'): string|int|null
    {
        return match ($column) {
            'issued_to', 'attention', 'phone', 'workers_count', 'country', 'withdraw_reason', 'remarks' => $advice->{$column},
            'clab_id' => $advice->contractor?->clab_id,
            'payment_type' => $advice->typeLabel(),
            // Plain in the CSV file, so a spreadsheet can add it up; "7,792.70" on the page
            'amount', 'sst', 'total' => $dateFormat === 'Y-m-d' ? $advice->{$column} : number_format((float) $advice->{$column}, 2),
            'issued_on' => $advice->issued_on->format($dateFormat),
            'status' => $advice->statusLabel(),
            'receipt_no' => $advice->receipt?->receipt_no,
            'paid_on' => $advice->receipt?->received_on->format($dateFormat),
            'created_by' => $advice->created_by_name,
            default => null,
        };
    }
}
