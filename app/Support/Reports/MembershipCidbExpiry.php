<?php

namespace App\Support\Reports;

use App\Models\Contractor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Contractor: contractors whose CLAB membership or CIDB registration has expired, or expires within the days chosen,
 * the soonest first, with how many active workers each has (what is at stake when they lapse).
 */
class MembershipCidbExpiry extends Report
{
    public const KEY = 'membership-cidb-expiry';

    public const CODE = 'CT01';

    public const MODULE = 'contractor';

    public const NAME = 'Membership and CIDB expiry';

    public const DESCRIPTION = 'Contractors whose membership or CIDB has expired or expires soon.';

    private const DOCUMENTS = ['both' => 'Membership or CIDB', 'membership' => 'Membership', 'cidb' => 'CIDB'];

    private const DATES = ['membership' => 'contractors.membership_expires_at', 'cidb' => 'contractors.cidb_expires_at'];

    public function fields(): array
    {
        return [
            'document' => ['label' => 'Expiring', 'type' => 'select', 'options' => self::DOCUMENTS, 'default' => 'both'],
            'within' => ['label' => 'When', 'type' => 'select', 'options' => self::EXPIRY_WINDOWS, 'default' => '60'],
            'status' => ['label' => 'Contractor status', 'type' => 'select',
                'options' => ['all' => 'Any status'] + array_map(fn (array $status) => $status['label'], Contractor::STATUSES), 'default' => 'active'],
        ];
    }

    public function columns(): array
    {
        return [
            ['label' => 'CLAB ID'],
            ['label' => 'Contractor'],
            ['label' => 'Status'],
            ['label' => 'Membership expires'],
            ['label' => 'CIDB grade'],
            ['label' => 'CIDB expires'],
            ['label' => 'Active workers', 'align' => 'end'],
        ];
    }

    /** The soonest date first, whichever of the two it is. */
    public function query(): Builder
    {
        [$membership, $cidb] = array_values(self::DATES);

        return $this->contractors()
            ->where(function (Builder $query) {
                foreach ($this->dates() as $column) {
                    $query->orWhere(fn (Builder $q) => $this->expiring($q, $column));
                }
            })
            ->withActiveWorkerCount()
            ->orderByRaw(match ($this->filters['document']) {
                'membership' => $membership,
                'cidb' => $cidb,
                default => "case when {$membership} is null then {$cidb} when {$cidb} is null then {$membership} when {$membership} < {$cidb} then {$membership} else {$cidb} end",
            })
            ->orderBy('contractors.id');
    }

    public function cells(object $row): array
    {
        return [
            $row->clab_id,
            ['text' => $row->name, 'href' => route('contractors.show', $row)],
            ['text' => $row->statusLabel(), 'color' => $row->statusColor()],
            $this->expiryCell($row->membership_expires_at),
            $row->cidb_grade,
            $this->expiryCell($row->cidb_expires_at),
            (int) $row->active_workers,
        ];
    }

    public function shownFor(): array
    {
        return [
            $this->filters['status'] === 'all' ? 'Contractors of any status' : Contractor::STATUSES[$this->filters['status']]['label'].' contractors',
            str(self::DOCUMENTS[$this->filters['document']])->replace('Membership', 'membership')->toString().' '.$this->expiringInWords(),
            'as of '.today()->format('d M Y'),
        ];
    }

    /** For each document chosen: how many have expired, and how many expire within the days chosen. */
    public function summary(): array
    {
        $soon = $this->filters['within'] !== 'expired';
        $query = $this->contractors()->toBase();

        foreach ($this->dates() as $document => $column) {
            $query->selectRaw("sum(case when {$column} < ? then 1 else 0 end) as {$document}_expired", [today()]);
            if ($soon) {
                $query->selectRaw("sum(case when {$column} >= ? and {$column} <= ? then 1 else 0 end) as {$document}_soon", [today(), today()->addDays((int) $this->filters['within'])]);
            }
        }

        $counts = $query->first();
        $label = fn (string $document) => $document === 'cidb' ? 'CIDB' : 'Membership';

        return $this->dates()->keys()->flatMap(fn (string $document) => [
            ['label' => $label($document).' expired', 'value' => (int) $counts->{"{$document}_expired"}, 'tone' => 'expired'],
            ...($soon ? [['label' => $label($document).' within '.$this->filters['within'].' days', 'value' => (int) $counts->{"{$document}_soon"}, 'tone' => 'soon']] : []),
        ])->values()->all();
    }

    /** Memberships and CIDB side by side: expired, then by month of expiry; or, already expired, by how long ago. */
    public function charts(): array
    {
        $series = ['membership' => ['label' => 'Membership', 'color' => 'indigo'], 'cidb' => ['label' => 'CIDB', 'color' => 'amber']];

        return [[
            'key' => 'when',
            'title' => $this->filters['within'] === 'expired' ? 'How long ago they expired' : 'When they expire',
            'description' => ($this->filters['status'] === 'all' ? 'Contractors of any status' : Contractor::STATUSES[$this->filters['status']]['label'].' contractors')
                .($this->filters['within'] === 'expired' ? ', by how long ago.' : ': already expired, then by month.'),
            'layout' => 'group',
            'series' => array_intersect_key($series, $this->dates()->all()),
            'rows' => $this->expiryRows($this->contractors(), $this->dates()->all()),
        ]];
    }

    /** Contractors of the status chosen; CLAB's own record is never one of them. */
    private function contractors(): Builder
    {
        return Contractor::query()
            ->when($this->filters['status'] !== 'all', fn (Builder $query) => $query->where('contractors.status', $this->filters['status']));
    }

    /**
     * The expiry dates of the documents chosen.
     *
     * @return Collection<string, string>
     */
    private function dates(): Collection
    {
        return collect(self::DATES)->only($this->filters['document'] === 'both' ? ['membership', 'cidb'] : [$this->filters['document']]);
    }
}
