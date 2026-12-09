<?php

namespace App\Livewire;

use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\RecentView;
use App\Models\SpecialPassApplication;
use App\Models\Worker;
use Livewire\Component;

/**
 * ⌘K search in the header, on every page. Finds records as well as menus, by what CLAB staff search most
 * (7 Dec 2026): passport no., then company name, then CLAB ID; also permit no., worker name, SSM no. and
 * reference nos. An exact number comes first, so Enter opens it. With nothing typed: recently viewed,
 * actions and menus. Management find contractors and labours too (view only), and approval requests.
 */
class GlobalSearch extends Component
{
    public const PER_GROUP = 5;

    /** Records are searched from this many characters; menus match from the first. */
    public const MIN_LENGTH = 2;

    /** Group order when matches are equally good. */
    private const ORDER = ['recent' => 0, 'labours' => 1, 'contractors' => 2, 'applications' => 3, 'requests' => 3, 'actions' => 4, 'menus' => 5];

    public string $query = '';

    /**
     * Result groups, best match first. Each: key, heading, items (icon, title, meta, note, badge, url, rank).
     */
    public function groups(): array
    {
        $q = trim($this->query);
        $staff = auth()->user()->can('staff');

        if ($q === '') {
            return array_values(array_filter([
                $this->recent(),
                $staff ? $this->group('actions', 'Actions', $this->actions('')) : null,
                $this->group('menus', 'Menus', $this->menus('')),
            ], fn ($g) => $g && $g['items']));
        }

        $records = mb_strlen($q) >= self::MIN_LENGTH
            ? [$this->labours($q), $this->contractors($q), $staff ? $this->applications($q) : $this->approvalRequests($q)]
            : [];

        $groups = array_filter([
            ...$records,
            $staff ? $this->group('actions', 'Actions', [...$this->recordActions($records), ...$this->actions($q)]) : null,
            $this->group('menus', 'Menus', $this->menus($q)),
        ], fn ($g) => $g && $g['items']);

        usort($groups, fn ($a, $b) => [$a['rank'], self::ORDER[$a['key']]] <=> [$b['rank'], self::ORDER[$b['key']]]);

        return $groups;
    }

    // ----- Records -----

    private function labours(string $q): ?array
    {
        $Q = mb_strtoupper($q);
        $query = Worker::query()->where(fn ($w) => $w
            ->where('passport_no', 'like', $q.'%')->orWhere('old_passport_no', 'like', $q.'%')
            ->orWhere('permit_no', 'like', $q.'%')->orWhere('name', 'like', '%'.$q.'%'));

        $workers = (clone $query)->with('contractor:id,name')
            ->orderByRaw('case when passport_no = ? or permit_no = ? then 0 when old_passport_no = ? then 1 when passport_no like ? then 2 else 3 end', [$Q, $Q, $Q, $Q.'%'])
            ->orderBy('name')->limit(self::PER_GROUP)->get();

        return $this->group('labours', 'Labours', $workers->map(fn (Worker $w) => $this->workerItem($w, $Q))->all(), $query->count(),
            auth()->user()->can('staff') ? route('labour.workers', ['search' => $q]) : null);
    }

    private function contractors(string $q): ?array
    {
        $Q = mb_strtoupper($q);
        $query = Contractor::query()->where(fn ($c) => $c
            ->where('name', 'like', '%'.$q.'%')->orWhere('clab_id', 'like', '%'.$q.'%')->orWhere('ssm_no', 'like', $q.'%'));

        $contractors = (clone $query)
            ->orderByRaw('case when clab_id = ? or ssm_no = ? or upper(name) = ? then 0 when clab_id like ? then 1 when name like ? then 2 else 3 end', [$Q, $Q, $Q, '%'.$Q, $q.'%'])
            ->orderBy('name')->limit(self::PER_GROUP)->get();

        return $this->group('contractors', 'Contractors', $contractors->map(fn (Contractor $c) => $this->contractorItem($c, $Q))->all(), $query->count(),
            auth()->user()->can('staff') ? route('contractors.index', ['search' => $q]) : null);
    }

    /** Staff: leave, special pass and local transfer by reference no. (only when the search has a digit). */
    private function applications(string $q): ?array
    {
        if (! preg_match('/\d/', $q)) {
            return null;
        }

        $Q = mb_strtoupper($q);
        $like = '%'.$q.'%';
        $rank = fn (string $ref) => $ref === $Q ? 0 : (str_starts_with($ref, $Q) ? 1 : 2);

        $items = [
            ...LeaveApplication::with('worker:id,name')->where('reference_no', 'like', $like)->latest('applied_at')->limit(self::PER_GROUP)->get()
                ->map(fn ($l) => ['key' => 'leave-'.$l->id, 'icon' => 'calendar', 'title' => $l->reference_no,
                    'meta' => 'Leave · '.$l->worker->name.' · '.$l->leave_from->format('d M Y').' – '.$l->return_by->format('d M Y'),
                    'badge' => [$l->statusLabel(), $l->statusColor()], 'url' => route('labour.leave', ['view' => $l->id]), 'rank' => $rank($l->reference_no)]),
            ...SpecialPassApplication::with('contractor:id,name')->where('reference_no', 'like', $like)->latest('applied_at')->limit(self::PER_GROUP)->get()
                ->map(fn ($a) => ['key' => 'spa-'.$a->id, 'icon' => 'id-card', 'title' => $a->reference_no,
                    'meta' => 'Special pass · '.$a->contractor->name.' · '.$a->reason,
                    'badge' => [$a->statusLabel(), $a->statusColor()],
                    'url' => route('contractors.show', ['contractor' => $a->contractor_id, 'tab' => 'special-pass', 'application' => $a->id]), 'rank' => $rank($a->reference_no)]),
            ...LocalTransfer::with('fromContractor:id,name', 'toContractor:id,name')->where('reference_no', 'like', $like)->latest('submitted_at')->limit(self::PER_GROUP)->get()
                ->map(fn ($t) => ['key' => 'lt-'.$t->id, 'icon' => 'arrow-left-right', 'title' => $t->reference_no,
                    'meta' => 'Local transfer · '.$t->fromContractor->name.' → '.$t->toContractor->name,
                    'badge' => [$t->stageLabel(), $t->stageColor()],
                    'url' => route('local-transfers.show', $t), 'rank' => $rank($t->reference_no)]),
        ];

        $total = LeaveApplication::where('reference_no', 'like', $like)->count()
            + SpecialPassApplication::where('reference_no', 'like', $like)->count()
            + LocalTransfer::where('reference_no', 'like', $like)->count();

        return $this->group('applications', 'Applications', collect($items)->sortBy('rank')->take(self::PER_GROUP)->values()->all(), $total);
    }

    /** Management: requests for approval, by reference no., worker, contractor or staff name. */
    private function approvalRequests(string $q): ?array
    {
        $Q = mb_strtoupper($q);
        $query = ApprovalRequest::search($q);
        $requests = (clone $query)->with(ApprovalRequest::withDetails())
            ->orderByRaw("status = 'pending' desc")->latest('requested_at')->limit(self::PER_GROUP)->get();

        $items = $requests->map(fn (ApprovalRequest $r) => [
            'key' => 'request-'.$r->id, 'icon' => $r->icon(), 'title' => $r->reference(),
            'meta' => $r->typeLabel().' · '.$r->summary(),
            'badge' => [$r->statusLabel(), $r->statusColor()],
            'url' => route('notifications', ['tab' => 'approvals', 'request' => $r->id]),
            'rank' => $r->reference() === $Q ? 0 : 3,
        ])->all();

        return $this->group('requests', 'Approval requests', $items, $query->count(),
            route('notifications', ['tab' => 'approvals', 'search' => $q, 'status' => '']));
    }

    private function recent(): ?array
    {
        $items = RecentView::latestFor(auth()->user())
            ->map(fn ($record) => $record instanceof Worker ? $this->workerItem($record) : $this->contractorItem($record))
            ->map(fn ($item) => ['key' => 'recent-'.$item['key']] + $item)
            ->all();

        return $this->group('recent', 'Recently viewed', $items);
    }

    private function workerItem(Worker $w, ?string $Q = null): array
    {
        return [
            'key' => 'worker-'.$w->id,
            'icon' => 'user',
            'title' => $w->name,
            'meta' => implode(' · ', array_filter([$w->passport_no, $w->contractor?->name])),
            'note' => match (true) {
                $Q === null => null,
                $w->old_passport_no === $Q && $w->passport_no !== $Q => 'Old passport',
                $w->permit_no === $Q => 'Permit no.',
                default => null,
            },
            'badge' => [$w->substatusLabel(), $w->statusColor()],
            'url' => route('labour.workers.show', $w),
            'rank' => match (true) {
                $Q === null => 9,
                $w->passport_no === $Q || $w->permit_no === $Q => 0,
                $w->old_passport_no === $Q => 1,
                str_starts_with((string) $w->passport_no, $Q) => 2,
                default => 3,
            },
            'id' => $w->id,
        ];
    }

    private function contractorItem(Contractor $c, ?string $Q = null): array
    {
        return [
            'key' => 'contractor-'.$c->id,
            'icon' => 'building',
            'title' => $c->name,
            'meta' => implode(' · ', array_filter([$c->clab_id, $c->state, number_format($c->workers).' '.str('worker')->plural($c->workers)])),
            'note' => $Q !== null && $c->ssm_no === $Q ? 'SSM no.' : null,
            'badge' => [$c->statusLabel(), $c->statusColor()],
            'url' => route('contractors.show', $c),
            'rank' => match (true) {
                $Q === null => 9,
                in_array($Q, [$c->clab_id, $c->ssm_no, mb_strtoupper($c->name)], true) => 0,
                str_ends_with((string) $c->clab_id, $Q) => 1,
                str_starts_with(mb_strtoupper($c->name), $Q) => 2,
                default => 3,
            },
            'id' => $c->id,
        ];
    }

    // ----- Actions and menus -----

    /** For the labour or contractor that matched exactly: what staff usually do next. */
    private function recordActions(array $groups): array
    {
        $top = fn (string $key) => collect($groups)->filter()->firstWhere('key', $key)['items'][0] ?? null;
        $actions = [];

        if (($worker = $top('labours')) && $worker['rank'] <= 1) {
            $actions[] = ['key' => 'apply-'.$worker['id'], 'icon' => 'calendar', 'title' => "Apply for leave for {$worker['title']}", 'url' => route('labour.leave', ['apply' => $worker['id']]), 'rank' => 1];
            $actions[] = ['key' => 'worker-status-'.$worker['id'], 'icon' => 'refresh-cw', 'title' => "Change status of {$worker['title']}", 'url' => route('labour.change-status', ['worker' => $worker['id']]), 'rank' => 1];
            $actions[] = ['key' => 'transfer-'.$worker['id'], 'icon' => 'arrow-left-right', 'title' => "Transfer {$worker['title']} to another contractor", 'url' => route('local-transfers.create', ['worker' => $worker['id']]), 'rank' => 1];
        }
        if (($contractor = $top('contractors')) && $contractor['rank'] === 0) {
            $actions[] = ['key' => 'contractor-status-'.$contractor['id'], 'icon' => 'refresh-cw', 'title' => "Change status of {$contractor['title']}", 'url' => route('contractors.change-status', ['contractor' => $contractor['id']]), 'rank' => 1];
            $actions[] = ['key' => 'special-pass-'.$contractor['id'], 'icon' => 'id-card', 'title' => "New special pass application for {$contractor['title']}", 'url' => route('contractors.special-passes.create', $contractor['id']), 'rank' => 1];
        }

        return $actions;
    }

    private function actions(string $q): array
    {
        return $this->matching([
            ['key' => 'new-leave', 'icon' => 'calendar', 'title' => 'New leave application', 'words' => 'apply leave cuti', 'url' => route('labour.leave', ['apply' => 'new'])],
            ['key' => 'new-transfer', 'icon' => 'arrow-left-right', 'title' => 'New local transfer', 'words' => 'move workers pindah', 'url' => route('local-transfers.create')],
            ['key' => 'new-workorder', 'icon' => 'id-card-lanyard', 'title' => 'New VDR workorder', 'words' => 'new workers quota visa', 'url' => route('vdr.workorders.create')],
        ], $q);
    }

    private function menus(string $q): array
    {
        $user = auth()->user();
        $staff = $user->can('staff');

        return $this->matching(array_filter([
            $staff ? ['key' => 'home', 'icon' => 'house', 'title' => 'Home', 'url' => route('home')] : null,
            $user->can('management') ? ['key' => 'dashboard', 'icon' => 'chart-column', 'title' => 'Dashboard', 'words' => 'statistics', 'url' => route('dashboard')] : null,
            $staff ? ['key' => 'contractor-dashboard', 'icon' => 'layout-dashboard', 'title' => 'Dashboard', 'meta' => 'Contractor', 'words' => 'statistics summary', 'url' => route('contractors.dashboard')] : null,
            $staff ? ['key' => 'contractors', 'icon' => 'building', 'title' => 'All contractors', 'meta' => 'Contractor', 'words' => 'company kontraktor syarikat', 'url' => route('contractors.index')] : null,
            $staff ? ['key' => 'contractor-status', 'icon' => 'refresh-cw', 'title' => 'Change Status', 'meta' => 'Contractor', 'words' => 'blacklist suspend', 'url' => route('contractors.change-status')] : null,
            $staff ? ['key' => 'labour-dashboard', 'icon' => 'layout-dashboard', 'title' => 'Dashboard', 'meta' => 'Labour', 'words' => 'statistics summary workers', 'url' => route('labour.dashboard')] : null,
            $staff ? ['key' => 'labours', 'icon' => 'users', 'title' => 'All labours', 'meta' => 'Labour', 'words' => 'workers pekerja', 'url' => route('labour.workers')] : null,
            $staff ? ['key' => 'labour-status', 'icon' => 'refresh-cw', 'title' => 'Change Status', 'meta' => 'Labour', 'words' => 'workers runaway pekerja', 'url' => route('labour.change-status')] : null,
            $staff ? ['key' => 'leave', 'icon' => 'calendar', 'title' => 'Leave application', 'meta' => 'Labour', 'words' => 'cuti', 'url' => route('labour.leave')] : null,
            $staff ? ['key' => 'local-transfer-dashboard', 'icon' => 'layout-dashboard', 'title' => 'Dashboard', 'meta' => 'Local Transfer', 'words' => 'statistics summary', 'url' => route('local-transfers.dashboard')] : null,
            $staff ? ['key' => 'local-transfers', 'icon' => 'arrow-left-right', 'title' => 'All local transfers', 'meta' => 'Local Transfer', 'words' => 'move workers pindah', 'url' => route('local-transfers.index')] : null,
            $staff ? ['key' => 'vdr-dashboard', 'icon' => 'layout-dashboard', 'title' => 'Dashboard', 'meta' => 'VDR', 'words' => 'statistics summary new workers', 'url' => route('vdr.dashboard')] : null,
            $staff ? ['key' => 'vdr-workorders', 'icon' => 'id-card-lanyard', 'title' => 'All VDRs', 'meta' => 'VDR', 'words' => 'workorders new workers visa batch pekerja baru', 'url' => route('vdr.workorders.index')] : null,
            $staff ? ['key' => 'vdr-quotas', 'icon' => 'ticket', 'title' => 'Quota', 'meta' => 'VDR', 'words' => 'kuota kdn 446 clab client approval balance', 'url' => route('vdr.quotas.index')] : null,
            ['key' => 'approvals', 'icon' => 'clipboard-check', 'title' => $user->can('management') ? 'Approval requests' : 'My requests', 'meta' => 'Notifications', 'words' => 'approve approval', 'url' => route('notifications', ['tab' => 'approvals'])],
            ['key' => 'notifications', 'icon' => 'bell', 'title' => 'Notifications', 'words' => 'alerts messages', 'url' => route('notifications', ['tab' => 'notifications'])],
            ['key' => 'settings', 'icon' => 'settings', 'title' => 'Settings', 'url' => route('settings')],
            ['key' => 'profile', 'icon' => 'user', 'title' => 'Profile', 'words' => 'account password', 'url' => route('profile')],
        ]), $q);
    }

    /** Items whose title, section or keywords contain every word typed. A title typed in full ranks first. */
    private function matching(array $items, string $q): array
    {
        $words = array_filter(explode(' ', mb_strtolower($q)));

        return collect($items)
            ->filter(fn ($item) => collect($words)->every(fn ($word) => str_contains(mb_strtolower($item['title'].' '.($item['meta'] ?? '').' '.($item['words'] ?? '')), $word)))
            ->map(fn ($item) => $item + ['rank' => mb_strtolower($item['title']) === mb_strtolower($q) ? 0 : 50])
            ->values()->all();
    }

    private function group(string $key, string $heading, array $items, ?int $total = null, ?string $moreUrl = null): ?array
    {
        if (! $items) {
            return null;
        }

        $shown = count($items);
        $more = $total !== null && $total > $shown;

        return [
            'key' => $key,
            'heading' => $more ? "{$heading} · {$shown} of ".number_format($total) : $heading,
            'items' => $items,
            'more' => $more && $moreUrl ? ['label' => 'See all '.number_format($total).' '.mb_strtolower($heading).' matching “'.trim($this->query).'”', 'url' => $moreUrl] : null,
            'rank' => min(array_column($items, 'rank')),
        ];
    }

    public function render()
    {
        return view('livewire.global-search', ['groups' => $this->groups()]);
    }
}
