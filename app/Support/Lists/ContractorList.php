<?php

namespace App\Support\Lists;

use App\Models\Contractor;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Contractor > All contractors: every contractor registered with CLAB, CLAB's own record left out (ListDefinition). */
class ContractorList extends ListDefinition
{
    public const KEY = 'contractors';

    public const TITLE = 'Contractors';

    public const NOUN = 'contractor';

    public const MODULE = 'contractor';

    public const ROUTE = 'contractors.index';

    public const MODEL = Contractor::class;

    public const ID = 'contractors.id';

    public const FIRST = 'CLAB ID';

    /** "state" is HQ location: by state. */
    public const SORTABLE = [
        'clab_id' => 'contractors.clab_id', 'name' => 'contractors.name', 'registration_no' => 'contractors.registration_no',
        'ssm_no' => 'contractors.ssm_no', 'state' => 'contractors.state', 'pic_name' => 'contractors.pic_name', 'email' => 'contractors.email',
        'workers' => 'contractors.workers', 'status' => 'contractors.status', 'registered_at' => 'contractors.registered_at',
        'cidb_grade' => 'contractors.cidb_grade', 'cidb_expires_at' => 'contractors.cidb_expires_at', 'cidb_status' => 'contractors.cidb_expires_at',
        'membership_status' => 'contractors.membership_status', 'membership_expires_at' => 'contractors.membership_expires_at',
    ];

    public const COLUMNS = [
        'name' => 'Company',
        'registration_no' => 'Membership no.',
        'ssm_no' => 'SSM No.',
        'state' => 'HQ location',
        'address' => 'Address',
        'pic_name' => 'Person in charge',
        'phone' => 'Phone',
        'email' => 'Email',
        'workers' => 'Workers',
        'status' => 'Status',
        'registered_at' => 'Registered',
        'cidb_grade' => 'CIDB grade',
        'cidb_specializations' => 'CIDB specializations',
        'cidb_expires_at' => 'CIDB expiry',
        'cidb_status' => 'CIDB membership',
        'membership_status' => 'Membership',
        'membership_expires_at' => 'Membership expiry',
    ];

    public const DEFAULT_COLUMNS = [
        'name', 'ssm_no', 'state', 'pic_name', 'phone', 'workers', 'status', 'registered_at', 'cidb_grade', 'cidb_expires_at',
        'membership_status', 'membership_expires_at',
    ];

    public const NOTES = [
        'registration_no' => 'CLAB membership',
        'address' => 'The HQ\'s full address',
        'cidb_specializations' => 'Their codes, e.g. B04',
        'cidb_status' => 'Active until the CIDB expiry date',
    ];

    public const NUMERIC = ['workers'];

    /**
     * @param  array{search: string, status: string, membership: string, cidb: string, state: string, grade: string, expiring: bool, sortBy: string, sortDirection: string}  $filters
     */
    public static function query(array $filters, User $user): Builder
    {
        $column = self::SORTABLE[$filters['sortBy']] ?? 'contractors.registered_at';
        $direction = $filters['sortDirection'] === 'asc' ? 'asc' : 'desc';
        $search = trim($filters['search']);
        $term = '%'.$search.'%';

        return Contractor::query()
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('clab_id', 'like', $term)
                ->orWhere('name', 'like', $term)
                ->orWhere('registration_no', 'like', $term)
                ->orWhere('ssm_no', 'like', $term)
                ->orWhere('pic_name', 'like', $term)
                ->orWhere('hq_city', 'like', $term)
                ->orWhere('address_line_1', 'like', $term)
                ->orWhere('address_line_2', 'like', $term)
                ->orWhere('postcode', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhere('state', 'like', $term)))
            ->when(array_key_exists($filters['status'], Contractor::STATUSES), fn ($q) => $q->where('status', $filters['status']))
            ->when(array_key_exists($filters['membership'], Contractor::MEMBERSHIP_STATUSES), fn ($q) => $q->where('membership_status', $filters['membership']))
            ->when(array_key_exists($filters['cidb'], Contractor::CIDB_STATUSES), fn ($q) => $q->cidbStatus($filters['cidb']))
            ->when($filters['state'] !== '', fn ($q) => $q->where('state', $filters['state']))
            ->when($filters['grade'] !== '', fn ($q) => $q->where('cidb_grade', $filters['grade']))
            ->when($filters['expiring'], fn ($q) => $q->expiringSoon())
            ->orderBy($column, $direction)
            ->orderBy('contractors.id');
    }

    /** @param  Contractor  $record */
    public static function first(Model $record): string
    {
        return (string) $record->clab_id;
    }

    /** @param  Contractor  $contractor */
    public static function value(Model $contractor, string $column, string $dateFormat = 'Y-m-d'): string|int|null
    {
        return match ($column) {
            'name', 'registration_no', 'ssm_no', 'pic_name', 'phone', 'email', 'cidb_grade' => $contractor->{$column},
            'state' => $contractor->hqLocation(),
            'address' => implode(', ', $contractor->hqAddressLines()),
            'workers' => $contractor->workers,
            'status' => $contractor->statusLabel(),
            'cidb_specializations' => implode(', ', array_keys($contractor->specializations())),
            'cidb_status' => Contractor::CIDB_STATUSES[match (true) {
                ! $contractor->cidb_expires_at => 'unknown',
                $contractor->cidb_expires_at->lt(today()) => 'expired',
                default => 'valid',
            }]['label'],
            'membership_status' => $contractor->membershipLabel(),
            'registered_at', 'cidb_expires_at', 'membership_expires_at' => $contractor->{$column}?->format($dateFormat),
            default => null,
        };
    }
}
