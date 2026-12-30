<?php

namespace App\Support;

use App\Models\GreenCardReplacement;
use App\Models\OutsourceRenewal;
use App\Models\OutsourceRenewalWorker;
use App\Models\PaymentRequest;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The workorders with workers whose payment nobody has asked for yet, for Renewal > Dashboard and, by batch, VDR >
 * Dashboard (the user, 30 Dec 2026): a list each for FOMEMA, Lanjutan and the green card (LISTS), those waiting longest
 * first. Who waits is what New Payment Request goes by (waitingForLanjutan(), waitingForGreenCard(),
 * VdrBatchWorker::waitingToBePaidFor()). One whose request was rejected or cancelled is back.
 *
 * - FOMEMA: outsource, workers registered on FOMEMA, or appealing. PLKS, workers still to go to FWCMS/JIM who were on no
 *   request when the renewal was opened (PermitRenewalWorker::waitingForFomema()).
 * - Green card: replacements too, with the renewals of the worker's kind.
 * - VDR: FOMEMA until they are submitted to JIM (VdrBatchWorker::FOMEMA_DUE_AT); Lanjutan is their first PLKS.
 *
 * @phpstan-type Row array{key: string, workorder_no: string, text: string, note: ?string, workers: int, since: ?CarbonInterface, url: string, request_url: string}
 */
class PaymentsToRequest
{
    public const LISTS = ['fomema' => 'FOMEMA', 'lanjutan' => 'Lanjutan', 'green_card' => 'Green card'];

    /** How many workorders of a list show until it is opened. */
    public const SHOWN = 5;

    /**
     * @param  string  $kind  plks, outsource or vdr
     * @param  list<string>  $whole  the LISTS keys to give whole
     * @return array<string, array{label: string, total: int, rows: list<Row>}> by LISTS key; total: every workorder waiting, one with a checkup and an appeal to ask for twice
     */
    public static function of(string $kind, array $whole = []): array
    {
        return collect(self::LISTS)->map(function (string $label, string $list) use ($kind, $whole): array {
            $waiting = collect(self::sources($kind, $list))
                ->flatMap(fn (array $source): Collection => self::byWorkorder(...$source))
                ->sortBy([['since', 'asc'], ['id', 'asc']])->values();

            return [
                'label' => $kind === 'vdr' && $list === 'lanjutan' ? PaymentRequest::purposesFor('vdr')['lanjutan']['label'] : $label,
                'total' => $waiting->count(),
                'rows' => self::rows(in_array($list, $whole, true) ? $waiting : $waiting->take(self::SHOWN)),
            ];
        })->all();
    }

    /**
     * Who $list takes: each a query of workers, the purpose to ask for (PaymentRequest::PURPOSES) and the date they wait since.
     *
     * @return list<array{0: Builder, 1: string, 2: string}>
     */
    private static function sources(string $kind, string $list): array
    {
        if ($kind === 'vdr') {
            return [match ($list) {
                'fomema' => [VdrBatchWorker::waitingToBePaidFor('fomema', VdrBatchWorker::FOMEMA_DUE_AT), 'fomema', 'entry_date'],
                'lanjutan' => [VdrBatchWorker::waitingToBePaidFor('lanjutan'), 'lanjutan', 'jim_submitted_at'],
                'green_card' => [VdrBatchWorker::waitingToBePaidFor('green_card'), 'green_card', 'plks_printed_at'],
            }];
        }
        $plks = $kind === 'plks';
        $outsourceWorker = fn (Builder $worker) => $worker->where('type', 'outsource');

        return match ($list) {
            'fomema' => $plks
                ? [[PermitRenewalWorker::waitingForFomema()->join('permit_renewals', 'permit_renewals.id', '=', 'permit_renewal_workers.permit_renewal_id'), 'fomema', 'permit_renewals.submitted_at']]
                : [[OutsourceRenewalWorker::waitingForFomema(), 'fomema', 'fomema_registered_at'], [OutsourceRenewalWorker::waitingForFomema('fomema_appeal'), 'fomema_appeal', 'fomema_appealed_at']],
            'lanjutan' => [$plks ? [PermitRenewalWorker::waitingForLanjutan(), 'lanjutan', 'jim_submitted_at'] : [OutsourceRenewalWorker::waitingForLanjutan(), 'lanjutan', 'fwcms_submitted_at']],
            'green_card' => $plks
                ? [[PermitRenewalWorker::waitingForGreenCard(), 'green_card', 'jim_received_at'], [GreenCardReplacement::waitingForGreenCard()->whereDoesntHave('worker', $outsourceWorker), 'green_card', 'opened_at']]
                : [[OutsourceRenewalWorker::waitingForGreenCard(), 'green_card', 'epass_received_at'], [GreenCardReplacement::waitingForGreenCard()->whereHas('worker', $outsourceWorker), 'green_card', 'opened_at']],
        };
    }

    /** @return Collection<int, object{model: class-string, id: int, purpose: string, workers: int, since: string}> the workorders of $workers, counted in the database, each since its first worker waits */
    private static function byWorkorder(Builder $workers, string $purpose, string $since): Collection
    {
        [$model, $id] = match ($workers->getModel()::class) {
            PermitRenewalWorker::class => [PermitRenewal::class, 'permit_renewal_id'],
            OutsourceRenewalWorker::class => [OutsourceRenewal::class, 'outsource_renewal_id'],
            GreenCardReplacement::class => [GreenCardReplacement::class, 'green_card_replacements.id'],
            VdrBatchWorker::class => [VdrBatch::class, 'vdr_batch_id'],
        };

        return $workers->groupBy($id)->selectRaw("{$id} as id, count(*) as workers, min({$since}) as since")->toBase()->get()
            ->map(fn (object $row): object => (object) ['model' => $model, 'id' => (int) $row->id, 'purpose' => $purpose, 'workers' => (int) $row->workers, 'since' => substr((string) $row->since, 0, 10)]);
    }

    /**
     * @param  Collection<int, object>  $waiting  byWorkorder()
     * @return list<Row>
     */
    private static function rows(Collection $waiting): array
    {
        /** @var Collection<class-string, EloquentCollection> $records */
        $records = $waiting->groupBy('model')->map(fn (Collection $rows, string $model) => $model::query()
            ->with(match ($model) {
                OutsourceRenewal::class => [], VdrBatch::class => ['workorder.contractor'], default => ['contractor']
            })->findMany($rows->pluck('id')->unique())->keyBy('id'));

        return $waiting->map(function (object $row) use ($records): array {
            $record = $records[$row->model][$row->id];

            return [
                'key' => str(class_basename($row->model))->kebab()."-{$row->id}-{$row->purpose}",
                'workorder_no' => ($record instanceof VdrBatch ? 'Batch ' : '').PaymentRequest::numberOf($record),
                'text' => match (true) {
                    $record instanceof PermitRenewal => $record->contractor->name,
                    $record instanceof OutsourceRenewal => $record->batchLabel().' · '.$record->nationality,
                    $record instanceof VdrBatch => $record->workorder->contractor->name,
                    default => $record->contractorName(),
                },
                'note' => match (true) {
                    $record instanceof GreenCardReplacement => 'Replacement',
                    $row->purpose === 'fomema_appeal' => 'Appeal',
                    default => null,
                },
                'workers' => $row->workers,
                'since' => $row->since !== '' ? Carbon::parse($row->since) : null,
                'url' => match (true) {
                    $record instanceof PermitRenewal => route('renewals.show', $record),
                    $record instanceof OutsourceRenewal => route('outsource-renewals.show', $record),
                    $record instanceof VdrBatch => route('vdr.batches.show', $record),
                    default => route('green-cards.show', $record),
                },
                'request_url' => $record->paymentPage($row->purpose),
            ];
        })->values()->all();
    }
}
