<?php

namespace App\Support\Reports;

use App\Models\Contractor;
use App\Models\Worker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Labour: active workers whose permit or passport has expired, or expires within the days chosen, the soonest first,
 * so they can be renewed in time.
 */
class PermitPassportExpiry extends Report
{
    public const KEY = 'permit-passport-expiry';

    public const CODE = 'LB02';

    public const MODULE = 'labour';

    public const NAME = 'Permit and passport expiry';

    public const DESCRIPTION = 'Active workers whose permit or passport has expired or expires soon.';

    private const DOCUMENTS = ['both' => 'Permit or passport', 'permit' => 'Permit', 'passport' => 'Passport'];

    private const DATES = ['permit' => 'workers.permit_expires_at', 'passport' => 'workers.passport_expires_at'];

    public function fields(): array
    {
        return [
            'document' => ['label' => 'Expiring', 'type' => 'select', 'options' => self::DOCUMENTS, 'default' => 'both'],
            'within' => ['label' => 'When', 'type' => 'select', 'options' => self::EXPIRY_WINDOWS, 'default' => '60'],
            'type' => ['label' => 'Worker type', 'type' => 'select', 'options' => ['all' => 'Normal and Outsource'] + Worker::TYPES, 'default' => 'all'],
        ];
    }

    public function columns(): array
    {
        return [
            ['label' => 'Name'],
            ['label' => 'Passport no.'],
            ['label' => 'Contractor'],
            ['label' => 'Nationality'],
            ['label' => 'Type'],
            ['label' => 'Permit expires'],
            ['label' => 'Passport expires'],
        ];
    }

    /** The soonest date first, whichever of the two it is. */
    public function query(): Builder
    {
        [$permit, $passport] = array_values(self::DATES);

        return $this->workers()
            ->where(function (Builder $query) {
                foreach ($this->dates() as $column) {
                    $query->orWhere(fn (Builder $q) => $this->expiring($q, $column));
                }
            })
            ->with(['contractor' => fn ($query) => $query->withoutGlobalScope(Contractor::NOT_CLAB)])
            ->orderByRaw(match ($this->filters['document']) {
                'permit' => $permit,
                'passport' => $passport,
                default => "case when {$permit} is null then {$passport} when {$passport} is null then {$permit} when {$permit} < {$passport} then {$permit} else {$passport} end",
            })
            ->orderBy('workers.id');
    }

    public function cells(object $row): array
    {
        return [
            ['text' => $row->name, 'href' => route('labour.workers.show', $row->id)],
            $row->passport_no,
            $row->contractor?->name,
            $row->nationality,
            $row->typeLabel(),
            $this->expiryCell($row->permit_expires_at),
            $this->expiryCell($row->passport_expires_at),
        ];
    }

    public function shownFor(): array
    {
        return [
            $this->filters['type'] === 'all' ? 'Active workers' : 'Active '.Worker::TYPES[$this->filters['type']].' workers',
            str(self::DOCUMENTS[$this->filters['document']])->lower().' '.$this->expiringInWords(),
            'as of '.today()->format('d M Y'),
        ];
    }

    /** For each document chosen: how many have expired, and how many expire within the days chosen. */
    public function summary(): array
    {
        $soon = $this->filters['within'] !== 'expired';
        $query = $this->workers()->toBase();

        foreach ($this->dates() as $document => $column) {
            $query->selectRaw("sum(case when {$column} < ? then 1 else 0 end) as {$document}_expired", [today()]);
            if ($soon) {
                $query->selectRaw("sum(case when {$column} >= ? and {$column} <= ? then 1 else 0 end) as {$document}_soon", [today(), today()->addDays((int) $this->filters['within'])]);
            }
        }

        $counts = $query->first();

        return $this->dates()->keys()->flatMap(fn (string $document) => [
            ['label' => ucfirst($document).' expired', 'value' => (int) $counts->{"{$document}_expired"}, 'tone' => 'expired'],
            ...($soon ? [['label' => ucfirst($document).' within '.$this->filters['within'].' days', 'value' => (int) $counts->{"{$document}_soon"}, 'tone' => 'soon']] : []),
        ])->values()->all();
    }

    /** Permits and passports side by side: expired, then by month of expiry; or, already expired, by how long ago. */
    public function charts(): array
    {
        $series = ['permit' => ['label' => 'Permit', 'color' => 'indigo'], 'passport' => ['label' => 'Passport', 'color' => 'amber']];

        return [[
            'key' => 'when',
            'title' => $this->filters['within'] === 'expired' ? 'How long ago they expired' : 'When they expire',
            'description' => ($this->filters['type'] === 'all' ? 'Active workers' : 'Active '.Worker::TYPES[$this->filters['type']].' workers')
                .($this->filters['within'] === 'expired' ? ', by how long ago.' : ': already expired, then by month.'),
            'layout' => 'group',
            'series' => array_intersect_key($series, $this->dates()->all()),
            'rows' => $this->expiryRows($this->workers(), $this->dates()->all()),
        ]];
    }

    private function workers(): Builder
    {
        return Worker::query()
            ->where('workers.status', 'active')
            ->when($this->filters['type'] !== 'all', fn (Builder $query) => $query->where('workers.type', $this->filters['type']));
    }

    /**
     * The expiry dates of the documents chosen.
     *
     * @return Collection<string, string>
     */
    private function dates(): Collection
    {
        return collect(self::DATES)->only($this->filters['document'] === 'both' ? ['permit', 'passport'] : [$this->filters['document']]);
    }
}
