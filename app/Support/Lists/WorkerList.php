<?php

namespace App\Support\Lists;

use App\Models\Contractor;
use App\Models\User;
use App\Models\Worker;
use App\Models\WorkerPastPassport;
use App\Support\VdrBiodata;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Labour > All labours: every foreign worker on record with CLAB, across all contractors (ListDefinition). */
class WorkerList extends ListDefinition
{
    public const KEY = 'workers';

    public const TITLE = 'Workers';

    public const NOUN = 'worker';

    public const MODULE = 'labour';

    public const ROUTE = 'labour.workers';

    public const MODEL = Worker::class;

    public const ID = 'workers.id';

    public const FIRST = 'Passport no.';

    /** "contractor" sorts by company name; the 13-year limit by the date of entry it is counted from. */
    public const SORTABLE = [
        'passport_no' => 'workers.passport_no', 'name' => 'workers.name', 'contractor' => 'contractors.name', 'clab_id' => 'contractors.clab_id',
        'nationality' => 'workers.nationality', 'gender' => 'workers.gender', 'type' => 'workers.type', 'status' => 'workers.status',
        'substatus' => 'workers.substatus', 'permit_no' => 'workers.permit_no', 'biodata_type' => 'workers.biodata_type',
        'entered_at' => 'workers.entered_at', 'work_limit_at' => 'workers.entered_at',
        'permit_expires_at' => 'workers.permit_expires_at', 'passport_expires_at' => 'workers.passport_expires_at',
        'contract_expires_at' => 'workers.contract_expires_at', 'created_at' => 'workers.created_at',
    ];

    public const COLUMNS = [
        'name' => 'Worker',
        'contractor' => 'Contractor',
        'clab_id' => 'CLAB ID',
        'nationality' => 'Nationality',
        'gender' => 'Gender',
        'age' => 'Age',
        'type' => 'Type',
        'status' => 'Status',
        'substatus' => 'Substatus',
        'work_trade' => 'Work trades',
        'permit_no' => 'Permit no. (PLKS)',
        'entered_at' => 'Date entry',
        'years_in_malaysia' => 'Years in Malaysia',
        'work_limit_at' => '13-year limit',
        'permit_expires_at' => 'Permit expiry',
        'passport_expires_at' => 'Passport expiry',
        'contract_expires_at' => 'Contract expiry',
        'phone' => 'Phone',
        'email' => 'Email',
        'biodata_type' => 'Biodata type',
        'person_in_charge' => 'Person in charge (CLAB)',
        'created_at' => 'Added',
    ];

    public const DEFAULT_COLUMNS = ['name', 'contractor', 'nationality', 'type', 'status', 'substatus', 'entered_at', 'permit_expires_at', 'passport_expires_at'];

    public const NOTES = [
        'clab_id' => 'The contractor\'s',
        'age' => 'From the date of birth',
        'years_in_malaysia' => 'Since the date of entry',
        'work_limit_at' => 'The last day they may work in Malaysia',
        'contract_expires_at' => 'Outsource workers on CLAB\'s contract',
        'biodata_type' => 'From the VDR batch, such as CLAB BIO (IV) or OWN BIO – Outsource',
        'created_at' => 'When the record was added to SKIM',
    ];

    public const NUMERIC = ['age'];

    /**
     * Joined to the worker's contractor. It selects nothing: callers take the ids (ID), because sorting tens of
     * thousands of whole rows (by contractor name, say) is slow. The search finds a name, passport no., permit no.,
     * contractor or CLAB ID, and the start of an old or past passport no. (Worker::pastPassports).
     *
     * @param  array{search: string, status: string, substatus: string, type: string, nationality: string, passport: string, limit: string, expiring: bool, reportDue: bool, added: bool, clab: bool, sortBy: string, sortDirection: string}  $filters
     */
    public static function query(array $filters, User $user): Builder
    {
        $column = self::SORTABLE[$filters['sortBy']] ?? 'workers.name';
        $direction = $filters['sortDirection'] === 'desc' ? 'desc' : 'asc';
        $search = trim($filters['search']);
        $term = '%'.$search.'%';

        return Worker::query()
            ->join('contractors', 'contractors.id', '=', 'workers.contractor_id')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('workers.name', 'like', $term)
                ->orWhere('workers.passport_no', 'like', $term)
                ->orWhere('workers.old_passport_no', 'like', $search.'%')
                ->orWhereIn('workers.id', WorkerPastPassport::select('worker_id')->where('passport_no', 'like', $search.'%'))
                ->orWhere('workers.permit_no', 'like', $term)
                ->orWhere('contractors.name', 'like', $term)
                ->orWhere('contractors.clab_id', 'like', $term)))
            ->when(array_key_exists($filters['status'], Worker::STATUSES), fn ($q) => $q->where('workers.status', $filters['status']))
            ->when($filters['substatus'] !== '', fn ($q) => $q->where('workers.substatus', $filters['substatus']))
            ->when(array_key_exists($filters['type'], Worker::TYPES), fn ($q) => $q->where('workers.type', $filters['type']))
            ->when($filters['nationality'] !== '', fn ($q) => $q->where('workers.nationality', $filters['nationality']))
            ->when(isset(Worker::PASSPORT_EXPIRY[$filters['passport']]), fn ($q) => $q->passportExpiry($filters['passport']))
            ->when($filters['expiring'], fn ($q) => $q->expiringSoon())
            ->when($filters['added'], fn ($q) => $q->addedInMonth(today()))
            ->when(isset(Worker::WORK_LIMIT[$filters['limit']]), fn ($q) => $q->workLimit($filters['limit']))
            ->when($filters['clab'], fn ($q) => $q->where('contractors.clab_id', Contractor::CLAB_ID))
            ->when($filters['reportDue'], fn ($q) => $q->policeReportDue())
            ->orderBy($column, $direction)
            ->orderBy('workers.name');
    }

    public static function relations(array $columns): array
    {
        return in_array('work_trade', $columns, true) ? ['contractor', 'trades'] : ['contractor'];
    }

    /** @param  Worker  $record */
    public static function first(Model $record): string
    {
        return $record->passport_no;
    }

    /** @param  Worker  $worker */
    public static function value(Model $worker, string $column, string $dateFormat = 'Y-m-d'): string|int|null
    {
        return match ($column) {
            'name' => $worker->name,
            'contractor' => $worker->contractor->name,
            'clab_id' => $worker->contractor->clab_id,
            'nationality' => $worker->nationality,
            'gender' => $worker->genderLabel(),
            'age' => $worker->age(),
            'type' => $worker->typeLabel(),
            'status' => $worker->statusLabel(),
            'substatus' => $worker->substatusLabel(),
            'work_trade' => implode(', ', $worker->workTradeLabels()) ?: null,
            'permit_no' => $worker->permit_no,
            'years_in_malaysia' => $worker->yearsInMalaysia(),
            'work_limit_at' => $worker->workLimitDate()?->format($dateFormat),
            'entered_at', 'permit_expires_at', 'passport_expires_at', 'contract_expires_at', 'created_at' => $worker->{$column}?->format($dateFormat),
            'phone' => $worker->phone,
            'email' => $worker->email,
            'biodata_type' => $worker->biodata_type === null ? null : VdrBiodata::TYPES[$worker->biodata_type] ?? strtoupper($worker->biodata_type),
            'person_in_charge' => $worker->person_in_charge,
            default => null,
        };
    }
}
