<?php

namespace App\Livewire;

use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\LeaveApplication;
use App\Models\LocalTransfer;
use App\Models\PaymentAdvice;
use App\Models\Receipt;
use App\Models\RecentView;
use App\Models\SpecialPassApplication;
use App\Models\Worker;
use App\Models\WorkerPastPassport;
use Livewire\Component;

/**
 * ⌘K (Ctrl K on Windows) search in the header, on every page. Finds records as well as menus, by what CLAB staff search most
 * (7 Dec 2026): passport no., then company name, then CLAB ID; also permit no., worker name, SSM no. and
 * reference nos. An exact number comes first, so Enter opens it. With nothing typed: recently viewed,
 * actions and menus, from the modules the user opens. Management find approval requests too.
 */
class GlobalSearch extends Component
{
    public const PER_GROUP = 5;

    /** Records are searched from this many characters; menus match from the first. */
    public const MIN_LENGTH = 2;

    /** Group order when matches are equally good. */
    private const ORDER = ['recent' => 0, 'labours' => 1, 'contractors' => 2, 'applications' => 3, 'requests' => 3, 'receipts' => 3, 'payment-advices' => 3, 'actions' => 4, 'menus' => 5];

    public string $query = '';

    /**
     * Result groups, best match first. Each: key, heading, items (icon, title, meta, note, badge, url, rank).
     */
    public function groups(): array
    {
        $q = trim($this->query);

        if ($q === '') {
            return array_values(array_filter([
                $this->recent(),
                $this->group('actions', 'Actions', $this->actions('')),
                $this->group('menus', 'Menus', $this->menus('')),
            ], fn ($g) => $g && $g['items']));
        }

        $records = mb_strlen($q) >= self::MIN_LENGTH
            ? [
                $this->opens('labour') ? $this->labours($q) : null,
                $this->opens('contractor') ? $this->contractors($q) : null,
                $this->applications($q),
                $this->approvalRequests($q),
                $this->opens('finance') ? $this->receipts($q) : null,
                $this->opens('finance') ? $this->paymentAdvices($q) : null,
            ]
            : [];

        $groups = array_filter([
            ...$records,
            $this->group('actions', 'Actions', [...$this->recordActions($records), ...$this->actions($q)]),
            $this->group('menus', 'Menus', $this->menus($q)),
        ], fn ($g) => $g && $g['items']);

        usort($groups, fn ($a, $b) => [$a['rank'], self::ORDER[$a['key']]] <=> [$b['rank'], self::ORDER[$b['key']]]);

        return $groups;
    }

    /** Whether the user opens a module (Super Admin > Users): its records and pages. */
    private function opens(string $module): bool
    {
        return auth()->user()->canOpen($module);
    }

    /** Whether the user may add and change in a module (not view only there): its actions. */
    private function edits(string $module): bool
    {
        return auth()->user()->canEdit($module);
    }

    // ----- Records -----

    /**
     * Workers by passport no. (theirs now, the old one or any past passport: Worker::pastPassports), permit no. or name.
     * An exact passport or permit no. first, then an old or past passport no. Someone who came back has an old record
     * too (Worker::cameBackAs()): the one they have now comes first, also by a passport no. it no longer has.
     */
    private function labours(string $q): ?array
    {
        $Q = mb_strtoupper($q);
        $query = Worker::query()->where(fn ($w) => $w
            ->where('passport_no', 'like', $q.'%')->orWhere('old_passport_no', 'like', $q.'%')
            ->orWhereIn('id', WorkerPastPassport::select('worker_id')->where('passport_no', 'like', $q.'%'))
            ->orWhere('permit_no', 'like', $q.'%')->orWhere('name', 'like', '%'.$q.'%'));

        $workers = (clone $query)->with(['contractor:id,name', 'pastPassports' => fn ($past) => $past->where('passport_no', $Q)])
            ->orderByRaw('case when came_back_as_id is null and (passport_no = ? or permit_no = ?) then 0 when passport_no = ? or permit_no = ? or old_passport_no = ? or id in (select worker_id from worker_past_passports where passport_no = ?) then 1 when passport_no like ? then 2 else 3 end', [...array_fill(0, 6, $Q), $Q.'%'])
            ->orderByRaw('came_back_as_id is not null')->orderBy('name')->limit(self::PER_GROUP)->get();

        return $this->group('labours', 'Labours', $workers->map(fn (Worker $w) => $this->workerItem($w, $Q))->all(), $query->count(),
            route('labour.workers', ['search' => $q]));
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
            route('contractors.index', ['search' => $q]));
    }

    /** Leave, special pass and local transfer by reference no. (only when the search has a digit), from the modules they open. */
    private function applications(string $q): ?array
    {
        if (! preg_match('/\d/', $q)) {
            return null;
        }

        $Q = mb_strtoupper($q);
        $like = '%'.$q.'%';
        $rank = fn (string $ref) => $ref === $Q ? 0 : (str_starts_with($ref, $Q) ? 1 : 2);

        $leave = $this->opens('labour');
        $specialPass = $this->opens('contractor');
        $transfer = $this->opens('local-transfer');

        $items = [
            ...! $leave ? [] : LeaveApplication::with('worker:id,name')->where('reference_no', 'like', $like)->latest('applied_at')->limit(self::PER_GROUP)->get()
                ->map(fn ($l) => ['key' => 'leave-'.$l->id, 'icon' => 'calendar', 'title' => $l->reference_no,
                    'meta' => 'Leave · '.$l->worker->name.' · '.$l->leave_from->format('d M Y').' – '.$l->return_by->format('d M Y'),
                    'badge' => [$l->statusLabel(), $l->statusColor()], 'url' => route('labour.leave', ['view' => $l->id]), 'rank' => $rank($l->reference_no)]),
            ...! $specialPass ? [] : SpecialPassApplication::with('contractor:id,name')->where('reference_no', 'like', $like)->latest('applied_at')->limit(self::PER_GROUP)->get()
                ->map(fn ($a) => ['key' => 'spa-'.$a->id, 'icon' => 'id-card', 'title' => $a->reference_no,
                    'meta' => 'Special pass · '.$a->contractor->name.' · '.$a->reason,
                    'badge' => [$a->statusLabel(), $a->statusColor()],
                    'url' => route('contractors.show', ['contractor' => $a->contractor_id, 'tab' => 'special-pass', 'application' => $a->id]), 'rank' => $rank($a->reference_no)]),
            ...! $transfer ? [] : LocalTransfer::with('fromContractor:id,name', 'toContractor:id,name', 'approvalRequest.steps')->where('reference_no', 'like', $like)->latest('submitted_at')->limit(self::PER_GROUP)->get()
                ->map(fn ($t) => ['key' => 'lt-'.$t->id, 'icon' => 'handshake', 'title' => $t->reference_no,
                    'meta' => 'Local transfer · '.$t->fromContractor->name.' → '.$t->toContractor->name,
                    'badge' => [$t->stageLabel(), $t->stageColor()],
                    'url' => route('local-transfers.show', $t), 'rank' => $rank($t->reference_no)]),
        ];

        $total = ($leave ? LeaveApplication::where('reference_no', 'like', $like)->count() : 0)
            + ($specialPass ? SpecialPassApplication::where('reference_no', 'like', $like)->count() : 0)
            + ($transfer ? LocalTransfer::where('reference_no', 'like', $like)->count() : 0);

        return $this->group('applications', 'Applications', collect($items)->sortBy('rank')->take(self::PER_GROUP)->values()->all(), $total);
    }

    /**
     * Requests for approval the user has a hand in (every one for the CEO): by reference no., worker, contractor or
     * staff name, with the status as they see it (their own part until the CEO decides).
     */
    private function approvalRequests(string $q): ?array
    {
        $Q = mb_strtoupper($q);
        $query = ApprovalRequest::visibleTo(auth()->user())->search($q);
        $requests = (clone $query)->with(ApprovalRequest::withDetails())
            ->orderByRaw("status = 'pending' desc")->latest('requested_at')->limit(self::PER_GROUP)->get();

        $items = $requests->map(fn (ApprovalRequest $r) => [
            'key' => 'request-'.$r->id, 'icon' => $r->icon(), 'title' => $r->reference(),
            'meta' => $r->typeLabel().' · '.$r->summary(),
            'badge' => $r->statusFor(auth()->user()),
            'url' => route('notifications', ['tab' => 'approvals', 'request' => $r->id]),
            'rank' => $r->reference() === $Q ? 0 : 3,
        ])->all();

        return $this->group('requests', 'Approval Requests', $items, $query->count(),
            route('notifications', ['tab' => 'approvals', 'search' => $q, 'status' => '']));
    }

    /** Receipts by receipt no. or payment reference (only when the search has a digit): by payer is All receipts' own search. */
    private function receipts(string $q): ?array
    {
        if (! preg_match('/\d/', $q)) {
            return null;
        }

        $Q = mb_strtoupper($q);
        $query = Receipt::where(fn ($r) => $r->where('receipt_no', 'like', '%'.$q.'%')->orWhere('payment_ref', 'like', '%'.$q.'%'));
        $items = (clone $query)->orderByRaw('case when receipt_no = ? then 0 when payment_ref = ? then 1 else 2 end', [$Q, $q])
            ->latest('number')->limit(self::PER_GROUP)->get()
            ->map(fn (Receipt $r) => ['key' => 'receipt-'.$r->id, 'icon' => 'receipt-text', 'title' => $r->receipt_no,
                'meta' => $r->typeLabel().' · '.$r->received_from.' · RM '.number_format((float) $r->total, 2),
                'badge' => [$r->statusLabel(), $r->statusColor()], 'url' => route('finance.receipts.show', $r),
                'rank' => match (true) {
                    $r->receipt_no === $Q => 0, $r->payment_ref !== null && mb_strtoupper($r->payment_ref) === $Q => 1, default => 3
                }])->all();

        return $this->group('receipts', 'Receipts', $items, $query->count(), route('finance.receipts.index', ['search' => $q]));
    }

    /** Payment advices by number (P/EXT/038155); like receipts, only for something with a digit in it. */
    private function paymentAdvices(string $q): ?array
    {
        if (! preg_match('/\d/', $q)) {
            return null;
        }

        $Q = mb_strtoupper($q);
        $query = PaymentAdvice::where('advice_no', 'like', '%'.$q.'%');
        $items = (clone $query)->with('receipt')->orderByRaw('case when advice_no = ? then 0 else 1 end', [$Q])->latest('number')->limit(self::PER_GROUP)->get()
            ->map(fn (PaymentAdvice $a) => ['key' => 'advice-'.$a->id, 'icon' => 'send', 'title' => $a->advice_no,
                'meta' => $a->typeLabel().' · '.$a->issued_to.' · RM '.number_format((float) $a->total, 2),
                'badge' => [$a->statusLabel(), $a->statusColor()], 'url' => route('finance.advices.show', $a), 'rank' => $a->advice_no === $Q ? 0 : 3])->all();

        return $this->group('payment-advices', 'Payment advices', $items, $query->count(), route('finance.advices.index', ['search' => $q]));
    }

    private function recent(): ?array
    {
        $items = RecentView::latestFor(auth()->user())
            ->filter(fn ($record) => $this->opens($record instanceof Worker ? 'labour' : 'contractor'))
            ->map(fn ($record) => $record instanceof Worker ? $this->workerItem($record) : $this->contractorItem($record))
            ->map(fn ($item) => ['key' => 'recent-'.$item['key']] + $item)
            ->values()
            ->all();

        return $this->group('recent', 'Recently viewed', $items);
    }

    /** $Q: what was searched, in capitals, to say why the worker was found and rank them; none for a recent view. */
    private function workerItem(Worker $w, ?string $Q = null): array
    {
        $pastPassport = $Q !== null && $w->passport_no !== $Q
            && ($w->old_passport_no === $Q || ($w->relationLoaded('pastPassports') && $w->pastPassports->contains('passport_no', $Q)));

        return [
            'key' => 'worker-'.$w->id,
            'icon' => 'user',
            'title' => $w->name,
            'meta' => implode(' · ', array_filter([$w->passport_no, $w->contractor?->name])),
            'note' => match (true) {
                $Q === null => null,
                $pastPassport => 'Old passport',
                $w->permit_no === $Q => 'Permit no.',
                default => null,
            },
            'badge' => [$w->substatusLabel(), $w->statusColor()],
            'url' => route('labour.workers.show', $w),
            'rank' => match (true) {
                $Q === null => 9,
                $w->passport_no === $Q || $w->permit_no === $Q => 0,
                $pastPassport => 1,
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

        if (($worker = $top('labours')) && $worker['rank'] <= 1 && $this->edits('labour')) {
            $actions[] = ['key' => 'apply-'.$worker['id'], 'icon' => 'calendar', 'title' => "Apply for leave for {$worker['title']}", 'url' => route('labour.leave.create', ['worker' => $worker['id']]), 'rank' => 1];
            $actions[] = ['key' => 'worker-status-'.$worker['id'], 'icon' => 'refresh-cw', 'title' => "Change status of {$worker['title']}", 'url' => route('labour.change-status', ['worker' => $worker['id']]), 'rank' => 1];
        }
        if ($worker && $worker['rank'] <= 1 && $this->edits('local-transfer')) {
            $actions[] = ['key' => 'transfer-'.$worker['id'], 'icon' => 'handshake', 'title' => "Transfer {$worker['title']} to another contractor", 'url' => route('local-transfers.create', ['worker' => $worker['id']]), 'rank' => 1];
        }
        if (($contractor = $top('contractors')) && $contractor['rank'] === 0 && $this->edits('contractor')) {
            $actions[] = ['key' => 'contractor-status-'.$contractor['id'], 'icon' => 'refresh-cw', 'title' => "Change status of {$contractor['title']}", 'url' => route('contractors.change-status', ['contractor' => $contractor['id']]), 'rank' => 1];
            $actions[] = ['key' => 'special-pass-'.$contractor['id'], 'icon' => 'id-card', 'title' => "New special pass application for {$contractor['title']}", 'url' => route('contractors.special-passes.create', $contractor['id']), 'rank' => 1];
        }
        if ($contractor && $contractor['rank'] === 0 && $this->edits('finance')) {
            $actions[] = ['key' => 'advice-'.$contractor['id'], 'icon' => 'send', 'title' => "New payment advice for {$contractor['title']}", 'url' => route('finance.advices.create', ['contractor' => $contractor['id']]), 'rank' => 1];
            $actions[] = ['key' => 'receipt-'.$contractor['id'], 'icon' => 'receipt-text', 'title' => "New receipt for {$contractor['title']}", 'url' => route('finance.receipts.create', ['contractor' => $contractor['id']]), 'rank' => 1];
        }

        return $actions;
    }

    private function actions(string $q): array
    {
        return $this->matching(array_filter([
            $this->edits('labour') ? ['key' => 'new-leave', 'icon' => 'calendar', 'title' => 'New leave application', 'words' => 'apply leave cuti', 'url' => route('labour.leave.create')] : null,
            $this->edits('local-transfer') ? ['key' => 'new-transfer', 'icon' => 'handshake', 'title' => 'New local transfer', 'words' => 'move workers pindah', 'url' => route('local-transfers.create')] : null,
            $this->edits('vdr') ? ['key' => 'new-workorder', 'icon' => 'id-card-lanyard', 'title' => 'New VDR workorder', 'words' => 'new workers quota visa', 'url' => route('vdr.workorders.create')] : null,
            $this->edits('renewal') ? ['key' => 'new-payment-request', 'icon' => 'banknote', 'title' => 'New payment request', 'words' => 'renewal fomema lanjutan green card kad hijau bayaran', 'url' => route('payment-requests.create')] : null,
            $this->edits('finance') ? ['key' => 'new-payment-advice', 'icon' => 'send', 'title' => 'New payment advice', 'words' => 'finance quotation fees to pay bayaran', 'url' => route('finance.advices.create')] : null,
            $this->edits('finance') ? ['key' => 'new-receipt', 'icon' => 'receipt-text', 'title' => 'New receipt', 'words' => 'finance payment official resit bayaran', 'url' => route('finance.receipts.create')] : null,
        ]), $q);
    }

    private function menus(string $q): array
    {
        $user = auth()->user();

        return $this->matching(array_filter([
            ['key' => 'home', 'icon' => 'house', 'title' => 'Home', 'url' => route('home')],
            $user->can('management') ? ['key' => 'dashboard', 'icon' => 'chart-column', 'title' => 'Dashboard', 'words' => 'statistics', 'url' => route('dashboard')] : null,
            $this->opens('contractor') ? ['key' => 'contractor-dashboard', 'icon' => 'layout-dashboard', 'title' => 'Dashboard', 'meta' => 'Contractor', 'words' => 'statistics summary', 'url' => route('contractors.dashboard')] : null,
            $this->opens('contractor') ? ['key' => 'contractors', 'icon' => 'building', 'title' => 'All Contractors', 'meta' => 'Contractor', 'words' => 'company kontraktor syarikat', 'url' => route('contractors.index')] : null,
            $this->opens('contractor') ? ['key' => 'contractor-status', 'icon' => 'refresh-cw', 'title' => 'Change Status', 'meta' => 'Contractor', 'words' => 'blacklist suspend', 'url' => route('contractors.change-status')] : null,
            $this->opens('labour') ? ['key' => 'labour-dashboard', 'icon' => 'layout-dashboard', 'title' => 'Dashboard', 'meta' => 'Labour', 'words' => 'statistics summary workers', 'url' => route('labour.dashboard')] : null,
            $this->opens('labour') ? ['key' => 'labours', 'icon' => 'users', 'title' => 'All Labours', 'meta' => 'Labour', 'words' => 'workers pekerja', 'url' => route('labour.workers')] : null,
            $this->opens('labour') ? ['key' => 'labour-status', 'icon' => 'refresh-cw', 'title' => 'Change Status', 'meta' => 'Labour', 'words' => 'workers runaway pekerja', 'url' => route('labour.change-status')] : null,
            $this->opens('labour') ? ['key' => 'leave', 'icon' => 'calendar', 'title' => 'Leave Application', 'meta' => 'Labour', 'words' => 'cuti', 'url' => route('labour.leave')] : null,
            $this->opens('local-transfer') ? ['key' => 'local-transfer-dashboard', 'icon' => 'layout-dashboard', 'title' => 'Dashboard', 'meta' => 'Local Transfer', 'words' => 'statistics summary', 'url' => route('local-transfers.dashboard')] : null,
            $this->opens('local-transfer') ? ['key' => 'local-transfers', 'icon' => 'handshake', 'title' => 'All Local Transfers', 'meta' => 'Local Transfer', 'words' => 'move workers pindah', 'url' => route('local-transfers.index')] : null,
            $this->opens('vdr') ? ['key' => 'vdr-dashboard', 'icon' => 'layout-dashboard', 'title' => 'Dashboard', 'meta' => 'VDR', 'words' => 'statistics summary new workers', 'url' => route('vdr.dashboard')] : null,
            $this->opens('vdr') ? ['key' => 'vdr-workorders', 'icon' => 'id-card-lanyard', 'title' => 'All VDRs', 'meta' => 'VDR', 'words' => 'workorders new workers visa batch pekerja baru', 'url' => route('vdr.workorders.index')] : null,
            $this->opens('vdr') ? ['key' => 'vdr-quotas', 'icon' => 'ticket', 'title' => 'Quota', 'meta' => 'VDR', 'words' => 'kuota kdn 446 clab client approval balance', 'url' => route('vdr.quotas.index')] : null,
            $this->opens('renewal') ? ['key' => 'payment-requests', 'icon' => 'banknote', 'title' => 'Payment Requests', 'meta' => 'Renewal', 'words' => 'fomema lanjutan green card kad hijau to pay bayaran', 'url' => route('payment-requests.index')] : null,
            $this->opens('finance') ? ['key' => 'finance-dashboard', 'icon' => 'layout-dashboard', 'title' => 'Dashboard', 'meta' => 'Finance', 'words' => 'statistics summary payments received', 'url' => route('finance.dashboard')] : null,
            $this->opens('finance') ? ['key' => 'payment-advices', 'icon' => 'send', 'title' => 'Payment Advices', 'meta' => 'Finance', 'words' => 'quotation fees to pay awaiting bayaran', 'url' => route('finance.advices.index')] : null,
            $this->opens('finance') ? ['key' => 'receipts', 'icon' => 'receipt-text', 'title' => 'All Receipts', 'meta' => 'Finance', 'words' => 'official receipt payment resit bayaran', 'url' => route('finance.receipts.index')] : null,
            ['key' => 'approvals', 'icon' => 'clipboard-check', 'title' => $user->sendsForApproval() ? 'My Requests' : 'Approval Requests', 'meta' => $user->isCeo() ? null : 'Notifications', 'words' => 'approve approval', 'url' => route('notifications', ['tab' => 'approvals'])],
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
