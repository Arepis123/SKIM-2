<?php

namespace App\Support\Lists;

use App\Models\Contractor;
use App\Models\Receipt;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/** Finance > All receipts (ListDefinition). Cancelled receipts stay in the list, marked: their numbers were used. */
class ReceiptList extends ListDefinition
{
    public const KEY = 'receipts';

    public const TITLE = 'Receipts';

    public const NOUN = 'receipt';

    public const MODULE = 'finance';

    public const ROUTE = 'finance.receipts.index';

    public const MODEL = Receipt::class;

    public const ID = 'receipts.id';

    public const FIRST = 'Receipt no.';

    /** By number, not receipt_no: the region at its end would sort apart. */
    public const SORTABLE = [
        'receipt_no' => 'receipts.number', 'received_on' => 'receipts.received_on', 'received_from' => 'receipts.received_from',
        'workers_count' => 'receipts.workers_count', 'amount' => 'receipts.amount', 'sst' => 'receipts.sst', 'total' => 'receipts.total',
        'paid_on' => 'receipts.paid_on',
    ];

    public const COLUMNS = [
        'received_on' => 'Date',
        'received_from' => 'Received from',
        'clab_id' => 'CLAB ID',
        'payer_tin' => 'TIN number',
        'payer_roc' => 'ROC number',
        'payment_type' => 'Payment type',
        'workers_count' => 'Workers',
        'country' => 'Country',
        'amount' => 'Amount (RM)',
        'sst' => 'SST (RM)',
        'discount' => 'Discount (RM)',
        'total' => 'Total (RM)',
        'paid_by' => 'Paid by',
        'payment_ref' => 'Payment reference',
        'paid_on' => 'Paid on',
        'status' => 'Status',
        'cancel_reason' => 'Cancel reason',
        'remarks' => 'Remarks',
        'created_by' => 'Issued by',
    ];

    public const DEFAULT_COLUMNS = ['received_on', 'received_from', 'payment_type', 'workers_count', 'total', 'paid_by', 'status'];

    public const NOTES = [
        'received_on' => 'The receipt\'s date',
        'amount' => 'Before service tax, as printed: insurance with the insurer\'s SST',
        'sst' => 'CLAB\'s own service tax',
        'total' => 'With SST, less any discount',
        'payer_tin' => 'Of a payer who isn\'t a CLAB contractor',
        'payer_roc' => 'Of a payer who isn\'t a CLAB contractor',
        'paid_on' => 'When the contractor paid, if noted',
    ];

    public const NUMERIC = ['workers_count', 'amount', 'sst', 'discount', 'total'];

    /**
     * @param  array{search: string, type: string, status: string, from: ?string, to: ?string, sortBy: string, sortDirection: string}  $filters
     */
    public static function query(array $filters, User $user): Builder
    {
        $column = self::SORTABLE[$filters['sortBy']] ?? 'receipts.received_on';
        $direction = $filters['sortDirection'] === 'asc' ? 'asc' : 'desc';
        $search = trim($filters['search']);
        $term = '%'.$search.'%';

        return Receipt::query()
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->where('receipts.receipt_no', 'like', $term)
                ->orWhere('receipts.received_from', 'like', $term)
                ->orWhere('receipts.payment_ref', 'like', $term)
                ->orWhere('receipts.payer_tin', 'like', $term)
                ->orWhere('receipts.payer_roc', 'like', $term)
                ->orWhereIn('receipts.contractor_id', Contractor::includingClab()->select('id')
                    ->where(fn (Builder $contractor) => $contractor->where('clab_id', 'like', $term)->orWhere('name', 'like', $term)))))
            ->when(isset(Receipt::TYPES[$filters['type']]), fn (Builder $query) => $query->where('receipts.payment_type', $filters['type']))
            ->when($filters['status'] === 'issued', fn (Builder $query) => $query->issued())
            ->when($filters['status'] === 'cancelled', fn (Builder $query) => $query->whereNotNull('receipts.cancelled_at'))
            ->receivedBetween(self::day($filters['from']), self::day($filters['to']))
            ->orderBy($column, $direction)
            ->orderBy('receipts.number', $column === 'receipts.received_on' ? $direction : 'desc');
    }

    /** A date filter's day, or null: it comes from the page's address, so it may be anything. */
    public static function day(?string $date): ?Carbon
    {
        return $date !== null && Carbon::canBeCreatedFromFormat($date, 'Y-m-d') ? Carbon::createFromFormat('!Y-m-d', $date) : null;
    }

    public static function relations(array $columns): array
    {
        return array_intersect(['clab_id', 'received_from'], $columns) !== [] ? ['contractor:id,name,clab_id'] : [];
    }

    /** @param  Receipt  $record */
    public static function first(Model $record): string
    {
        return $record->receipt_no;
    }

    /** @param  Receipt  $receipt */
    public static function value(Model $receipt, string $column, string $dateFormat = 'Y-m-d'): string|int|null
    {
        return match ($column) {
            'received_from', 'payer_tin', 'payer_roc', 'workers_count', 'country', 'payment_ref', 'remarks', 'cancel_reason' => $receipt->{$column},
            'clab_id' => $receipt->contractor?->clab_id,
            'payment_type' => $receipt->typeLabel(),
            // Plain in the CSV file, so a spreadsheet can add it up; "7,792.70" on the page
            'amount', 'sst', 'discount', 'total' => $dateFormat === 'Y-m-d' ? $receipt->{$column} : number_format((float) $receipt->{$column}, 2),
            'paid_by' => $receipt->methodLabel(),
            'received_on', 'paid_on' => $receipt->{$column}?->format($dateFormat),
            'status' => $receipt->statusLabel(),
            'created_by' => $receipt->created_by_name,
            default => null,
        };
    }
}
