<?php

namespace App\Support\Reports;

use App\Models\VdrQuota;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * VDR: each quota approval (CLAB, client and Act 446) with its places approved, used and left, and those lost when it
 * expired with places unused.
 */
class VdrQuotaUsage extends Report
{
    public const KEY = 'vdr-quota-usage';

    public const CODE = 'VD01';

    public const MODULE = 'vdr';

    public const NAME = 'VDR quota usage';

    public const DESCRIPTION = 'Places approved, used and left on each quota, and those lost to expiry.';

    /** @var Collection<int, VdrQuota>|null */
    private ?Collection $every = null;

    private const STATE_COLORS = ['open' => 'green', 'expiring' => 'amber', 'used_up' => 'zinc', 'expired' => 'red'];

    public function fields(): array
    {
        return [
            'kind' => ['label' => 'Quota', 'type' => 'select',
                'options' => ['all' => 'CLAB, Client and 446'] + array_map(fn (array $kind) => $kind['label'], VdrQuota::KINDS), 'default' => 'all'],
            'state' => ['label' => 'Places', 'type' => 'select', 'options' => ['all' => 'Any'] + VdrQuota::STATES, 'default' => 'all'],
        ];
    }

    public function columns(): array
    {
        return [
            ['label' => 'Approval no.'],
            ['label' => 'Quota'],
            ['label' => 'For whom'],
            ['label' => 'Workorder'],
            ['label' => 'Approved', 'align' => 'end'],
            ['label' => 'Used', 'align' => 'end'],
            ['label' => 'Left', 'align' => 'end'],
            ['label' => 'Used %', 'align' => 'end'],
            ['label' => 'Expires'],
            ['label' => 'Places'],
        ];
    }

    /** CLAB's quotas, then the clients' and the 446s, each the soonest to expire first. */
    public function query(): Builder
    {
        return $this->quotas()
            ->with(['workorder.contractor', 'contractor'])
            ->orderByRaw("case vdr_quotas.kind when 'clab' then 0 when 'client' then 1 else 2 end")
            ->orderBy('vdr_quotas.expires_at')
            ->orderBy('vdr_quotas.id');
    }

    public function cells(object $row): array
    {
        $state = $this->state($row);

        return [
            $row->approval_no,
            VdrQuota::KINDS[$row->kind]['label'] ?? $row->kind,
            $row->forWhom(),
            $row->workorder ? ['text' => $row->workorder->workorder_no, 'href' => route('vdr.workorders.show', $row->workorder)] : null,
            (int) $row->approved_count,
            $row->used(),
            $row->balance(),
            $row->approved_count > 0 ? round($row->used() / $row->approved_count * 100).'%' : null,
            $this->expiryCell($row->expires_at),
            ['text' => VdrQuota::STATES[$state], 'color' => self::STATE_COLORS[$state]],
        ];
    }

    public function shownFor(): array
    {
        return [
            $this->filters['kind'] === 'all' ? 'CLAB, Client and 446 quotas' : VdrQuota::KINDS[$this->filters['kind']]['label'].' quotas',
            $this->filters['state'] === 'all' ? 'any places' : str(VdrQuota::STATES[$this->filters['state']])->lower()->toString(),
            'as of '.today()->format('d M Y'),
        ];
    }

    /** Places on every quota shown: those left are on valid quotas; those on expired quotas are lost. */
    public function summary(): array
    {
        $quotas = $this->every();
        [$expired, $valid] = $quotas->partition(fn (VdrQuota $quota) => $quota->isExpired());

        return [
            ['label' => 'Quotas', 'value' => $quotas->count()],
            ['label' => 'Places approved', 'value' => (int) $quotas->sum('approved_count')],
            ['label' => 'Used', 'value' => $quotas->sum(fn (VdrQuota $quota) => $quota->used())],
            ['label' => 'Left', 'value' => $valid->sum(fn (VdrQuota $quota) => $quota->balance())],
            ['label' => 'Lost to expiry', 'value' => $expired->sum(fn (VdrQuota $quota) => $quota->balance()), 'tone' => 'expired'],
        ];
    }

    /** For each kind of quota shown, its places stacked: used, left on valid quotas, and lost on expired ones. */
    public function charts(): array
    {
        $kinds = $this->every()->groupBy('kind');

        return [[
            'key' => 'places',
            'title' => 'Places on each kind of quota',
            'description' => 'Used, left on valid quotas, and lost on quotas that expired with places unused.',
            'layout' => 'stack',
            'horizontal' => true,
            'series' => ['used' => ['label' => 'Used', 'color' => 'teal'], 'left' => ['label' => 'Left', 'color' => 'indigo'], 'lost' => ['label' => 'Lost to expiry', 'color' => 'amber']],
            'rows' => collect(VdrQuota::KINDS)->only($kinds->keys())->map(function (array $kind, string $key) use ($kinds) {
                [$expired, $valid] = $kinds[$key]->partition(fn (VdrQuota $quota) => $quota->isExpired());

                return [
                    'label' => $kind['label'], 'title' => $kind['label'].' quotas',
                    'used' => $kinds[$key]->sum(fn (VdrQuota $quota) => $quota->used()),
                    'left' => $valid->sum(fn (VdrQuota $quota) => $quota->balance()),
                    'lost' => $expired->sum(fn (VdrQuota $quota) => $quota->balance()),
                ];
            })->values()->all(),
        ]];
    }

    /**
     * Every quota the filters give, loaded once for the figures and the chart.
     *
     * @return Collection<int, VdrQuota>
     */
    private function every(): Collection
    {
        return $this->every ??= $this->quotas()->get();
    }

    private function quotas(): Builder
    {
        return VdrQuota::query()
            ->withUsed()
            ->when($this->filters['kind'] !== 'all', fn (Builder $query) => $query->ofKind($this->filters['kind']))
            ->when($this->filters['state'] !== 'all', fn (Builder $query) => $query->inState($this->filters['state']));
    }

    /** A VdrQuota::STATES key: used up (nothing lost), else expired, expiring soon, or with places left. */
    private function state(VdrQuota $quota): string
    {
        return match (true) {
            $quota->used() >= $quota->approved_count => 'used_up',
            $quota->isExpired() => 'expired',
            $quota->expires_at->lte(today()->addDays(VdrQuota::EXPIRING_WITHIN)) => 'expiring',
            default => 'open',
        };
    }
}
