<?php

namespace App\Support;

use App\Models\HomeBox;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The main menu, in one place. The sidebar and the Home boxes (Settings > Menu: Boxes) are both
 * built from it, so a new module is added here once.
 */
class Menu
{
    /**
     * An item has a route, children (a group, such as Contractor), or neither yet (a placeholder that
     * links to "#"). "can" is the gate the user must pass, with its argument if it has one (a module: the staff
     * given it in Super Admin > Users); "current" is the route pattern (or patterns) that marks the item current,
     * when it is wider than the route itself.
     */
    private const SECTIONS = [
        [
            'heading' => 'Main',
            'items' => [
                ['key' => 'home', 'label' => 'Home', 'icon' => 'house', 'route' => 'home'],
                ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'chart-column', 'route' => 'dashboard', 'can' => 'management'],
                // The CEO's, in place of the header's bell: the Notifications page, which is their approval list alone
                ['key' => 'approval-requests', 'label' => 'Approval Requests', 'icon' => 'clipboard-check', 'route' => 'notifications', 'can' => 'ceo'],
                ['key' => 'contractor', 'label' => 'Contractor', 'icon' => 'building', 'can' => ['module', 'contractor'], 'children' => [
                    ['key' => 'contractor-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'contractors.dashboard'],
                    ['key' => 'contractors', 'label' => 'All Contractors', 'icon' => 'building', 'route' => 'contractors.index'],
                    ['key' => 'contractor-status', 'label' => 'Change Status', 'icon' => 'refresh-cw', 'route' => 'contractors.change-status'],
                ]],
                ['key' => 'labour', 'label' => 'Labour', 'icon' => 'users', 'can' => ['module', 'labour'], 'children' => [
                    ['key' => 'labour-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'labour.dashboard'],
                    ['key' => 'labours', 'label' => 'All Labours', 'icon' => 'users', 'route' => 'labour.workers',
                        'current' => ['labour.workers', 'labour.workers.*']],
                    ['key' => 'outsource-contracts', 'label' => 'Outsource Contracts', 'icon' => 'file-text', 'route' => 'labour.contracts'],
                    ['key' => 'labour-status', 'label' => 'Change Status', 'icon' => 'refresh-cw', 'route' => 'labour.change-status'],
                    ['key' => 'leave', 'label' => 'Leave Application', 'icon' => 'calendar', 'route' => 'labour.leave',
                        'current' => ['labour.leave', 'labour.leave.create', 'labour.leave.edit']],
                ]],
                ['key' => 'local-transfer', 'label' => 'Local Transfer', 'icon' => 'handshake', 'can' => ['module', 'local-transfer'], 'children' => [
                    ['key' => 'local-transfer-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'local-transfers.dashboard'],
                    ['key' => 'local-transfers', 'label' => 'All Local Transfers', 'icon' => 'handshake', 'route' => 'local-transfers.index',
                        'current' => ['local-transfers.index', 'local-transfers.create', 'local-transfers.edit', 'local-transfers.show']],
                ]],
                ['key' => 'vdr', 'label' => 'VDR', 'icon' => 'id-card-lanyard', 'can' => ['module', 'vdr'], 'children' => [
                    ['key' => 'vdr-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'vdr.dashboard'],
                    ['key' => 'vdr-workorders', 'label' => 'All VDRs', 'icon' => 'id-card-lanyard', 'route' => 'vdr.workorders.index',
                        'current' => ['vdr.workorders.*', 'vdr.batches.*']],
                    ['key' => 'vdr-quotas', 'label' => 'Quota', 'icon' => 'ticket', 'route' => 'vdr.quotas.index',
                        'current' => ['vdr.quotas.index', 'vdr.quotas.create', 'vdr.quotas.edit']],
                    ['key' => 'vdr-payment-requests', 'label' => 'Payment Requests', 'icon' => 'banknote', 'route' => 'vdr.payment-requests.index',
                        'current' => 'vdr.payment-requests.*'],
                    ['key' => 'vdr-payment-advices', 'label' => 'Payment Advices', 'icon' => 'send', 'route' => 'vdr.advices.index',
                        'current' => 'vdr.advices.*'],
                ]],
                // Not built yet: its page is the "page not found" screen
                ['key' => 'g1g3', 'label' => 'G1G3', 'icon' => 'id-card', 'can' => ['module', 'g1g3'], 'route' => 'g1g3.index', 'current' => 'g1g3.*'],
                ['key' => 'renewal', 'label' => 'Renewal', 'icon' => 'repeat-2', 'can' => ['module', 'renewal'], 'children' => [
                    ['key' => 'renewal-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'renewals.dashboard'],
                    ['key' => 'plks-renewals', 'label' => 'PLKS Renewal', 'icon' => 'repeat-2', 'route' => 'renewals.index',
                        'current' => ['renewals.index', 'renewals.create', 'renewals.show', 'renewals.jim-result']],
                    ['key' => 'outsource-renewals', 'label' => 'Outsource Renewal', 'icon' => 'users', 'route' => 'outsource-renewals.index',
                        'current' => ['outsource-renewals.*']],
                    ['key' => 'green-cards', 'label' => 'Green Card', 'icon' => 'id-card', 'route' => 'green-cards.index',
                        'current' => 'green-cards.*'],
                    ['key' => 'payment-requests', 'label' => 'Payment Requests', 'icon' => 'banknote', 'route' => 'payment-requests.index',
                        'current' => 'payment-requests.*'],
                    ['key' => 'renewal-payment-advices', 'label' => 'Payment Advices', 'icon' => 'send', 'route' => 'renewals.advices.index',
                        'current' => 'renewals.advices.*'],
                ]],
                ['key' => 'finance', 'label' => 'Finance', 'icon' => 'wallet', 'can' => ['module', 'finance'], 'children' => [
                    ['key' => 'finance-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'finance.dashboard'],
                    ['key' => 'payment-advices', 'label' => 'Payment Advices', 'icon' => 'send', 'route' => 'finance.advices.index',
                        'current' => 'finance.advices.*'],
                    ['key' => 'receipts', 'label' => 'All Receipts', 'icon' => 'receipt-text', 'route' => 'finance.receipts.index',
                        'current' => 'finance.receipts.*'],
                ]],
                // Everyone's: each report in it belongs to a module, and only those who open that module see it
                ['key' => 'report', 'label' => 'Report', 'icon' => 'file-text', 'route' => 'reports.index', 'current' => 'reports.*'],
            ],
        ],
        [
            'heading' => 'Super Admin',
            'can' => 'super-admin',
            'items' => [
                ['key' => 'configuration', 'label' => 'Configuration', 'icon' => 'cog', 'route' => 'configuration'],
                ['key' => 'activity-logs', 'label' => 'Activity Logs', 'icon' => 'clipboard-list', 'route' => 'activity-logs'],
                ['key' => 'users', 'label' => 'Users', 'icon' => 'user', 'route' => 'users.index', 'current' => 'users.*'],
            ],
        ],
    ];

    /**
     * What staff start from anywhere: the New menu on the sidebar's Home, and the search's actions ("New" and the label).
     * "module": who may change it (not view only there); "words": what else the search finds it by.
     */
    private const ACTIONS = [
        ['key' => 'new-leave', 'label' => 'leave application', 'icon' => 'calendar', 'words' => 'apply leave cuti', 'module' => 'labour', 'route' => 'labour.leave.create'],
        ['key' => 'new-transfer', 'label' => 'local transfer', 'icon' => 'handshake', 'words' => 'move workers pindah', 'module' => 'local-transfer', 'route' => 'local-transfers.create'],
        ['key' => 'new-workorder', 'label' => 'VDR workorder', 'icon' => 'id-card-lanyard', 'words' => 'new workers quota visa', 'module' => 'vdr', 'route' => 'vdr.workorders.create'],
        ['key' => 'new-plks-renewal', 'label' => 'PLKS renewal', 'icon' => 'repeat-2', 'words' => 'renew work permit pembaharuan', 'module' => 'renewal', 'route' => 'renewals.create'],
        ['key' => 'new-outsource-renewal', 'label' => 'outsource renewal', 'icon' => 'users', 'words' => 'renew work permit batch pembaharuan', 'module' => 'renewal', 'route' => 'outsource-renewals.create'],
        ['key' => 'new-green-card', 'label' => 'green card replacement', 'icon' => 'id-card', 'words' => 'renewal lost cidb new passport kad hijau hilang ganti gantian', 'module' => 'renewal', 'route' => 'green-cards.create'],
        ['key' => 'new-vdr-payment-request', 'label' => 'VDR payment request', 'icon' => 'banknote', 'words' => 'new workers fomema plks green card kad hijau bayaran', 'module' => 'vdr', 'route' => 'vdr.payment-requests.create'],
        ['key' => 'new-payment-request', 'label' => 'renewal payment request', 'icon' => 'banknote', 'words' => 'fomema lanjutan green card kad hijau bayaran', 'module' => 'renewal', 'route' => 'payment-requests.create'],
        ['key' => 'new-payment-advice', 'label' => 'payment advice', 'icon' => 'send', 'words' => 'finance quotation fees to pay bayaran', 'module' => 'finance', 'route' => 'finance.advices.create'],
        ['key' => 'new-receipt', 'label' => 'receipt', 'icon' => 'receipt-text', 'words' => 'finance payment official resit bayaran', 'module' => 'finance', 'route' => 'finance.receipts.create'],
    ];

    /**
     * What $user may start, in the modules they may change (ACTIONS).
     *
     * @return list<array{key: string, label: string, icon: string, words: string, url: string}>
     */
    public static function actions(User $user): array
    {
        return collect(self::ACTIONS)->filter(fn (array $action): bool => $user->canEdit($action['module']))
            ->map(fn (array $action): array => [...Arr::only($action, ['key', 'label', 'icon', 'words']), 'url' => route($action['route'])])
            ->values()->all();
    }

    /**
     * The sections and items this user may see, with URLs and the current item worked out.
     *
     * @return list<array{heading: string, items: list<array{key: string, label: string, icon: string, url: ?string, current: ?bool, children: list<array<string, mixed>>}>}>
     */
    public static function for(User $user): array
    {
        $allowed = fn (array $entry): bool => ! isset($entry['can']) || $user->can(...(array) $entry['can']);

        return collect(self::SECTIONS)
            ->filter($allowed)
            ->map(fn (array $section): array => [
                'heading' => $section['heading'],
                'items' => collect($section['items'])->filter($allowed)->map(fn (array $item): array => self::resolve($item))->values()->all(),
            ])
            ->filter(fn (array $section): bool => $section['items'] !== [])
            ->values()
            ->all();
    }

    /**
     * What the boxes on Home show: the user's modules, or the pages of one group once it is opened.
     * A group's box opens the group on Home; Home itself has no box. How the top-level boxes look is kept in
     * Configuration > Home > Boxes (HomeBox): their order within their section, the number key (1 to 9, "shortcut")
     * that opens each, and the photo with the point kept in view. A group's pages keep the menu's order, with no
     * number and no photo. Each box has a "size" in the mosaic (see mosaic()) and a "photo", or none (the teal box).
     *
     * @return array{group: ?array<string, mixed>, sections: list<array{heading: string, items: list<array<string, mixed>>}>}
     */
    public static function boxes(User $user, string $groupKey = ''): array
    {
        $sections = self::for($user);
        $group = collect($sections)->pluck('items')->flatten(1)
            ->first(fn (array $item): bool => $item['key'] === $groupKey && $item['children'] !== []);

        if ($group) {
            return ['group' => $group, 'sections' => [['heading' => $group['label'], 'items' => self::laidOut(
                array_map(fn (array $item): array => $item + ['shortcut' => null, 'photo' => null], $group['children']),
            )]]];
        }

        $settings = HomeBox::all()->keyBy('key');

        return ['group' => null, 'sections' => array_map(fn (array $section): array => [
            'heading' => $section['heading'],
            'items' => self::laidOut(self::inBoxOrder(
                collect($section['items'])->reject(fn (array $item): bool => $item['key'] === 'home'),
                $settings,
            )->map(fn (array $item): array => ($item['children'] ? ['url' => route('home', ['group' => $item['key']])] + $item : $item) + [
                'shortcut' => ($shortcut = $settings->get($item['key'])?->shortcut) ? (string) $shortcut : null,
                'photo' => $settings->get($item['key'])?->boxPhoto(),
            ])->values()->all()),
        ], $sections)];
    }

    /**
     * Every top-level box Super Admin arrange in Configuration, by section, in box order, whoever may see it.
     * "onlyFor": who alone have it as a box, when staff don't (the Dashboard is Management's and Super Admin's).
     *
     * @return array<string, list<array{key: string, label: string, icon: string, onlyFor: ?string}>>
     */
    public static function boxSections(): array
    {
        $settings = HomeBox::all()->keyBy('key');

        return collect(self::SECTIONS)->mapWithKeys(fn (array $section): array => [
            $section['heading'] => self::inBoxOrder(
                collect($section['items'])->reject(fn (array $item): bool => $item['key'] === 'home'),
                $settings,
            )->map(fn (array $item): array => [
                'key' => $item['key'],
                'label' => $item['label'],
                'icon' => $item['icon'],
                'onlyFor' => match ($section['can'] ?? $item['can'] ?? null) {
                    'super-admin' => 'Super Admin',
                    'management' => 'Management and Super Admin',
                    'ceo' => 'CEO',
                    default => null,
                },
            ])->all(),
        ])->all();
    }

    /**
     * Items in the order set in Configuration; one with no setting yet (a module added since) goes last, in menu order.
     *
     * @param  Collection<int, array<string, mixed>>  $items
     * @param  Collection<string, HomeBox>  $settings
     * @return Collection<int, array<string, mixed>>
     */
    private static function inBoxOrder(Collection $items, Collection $settings): Collection
    {
        return $items->sortBy(fn (array $item): int => $settings->get($item['key'])?->sort_order ?? PHP_INT_MAX)->values();
    }

    /**
     * One section's boxes with their size in the mosaic.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function laidOut(array $items): array
    {
        return array_map(fn (array $item, string $size): array => $item + ['size' => $size], $items, self::mosaic(count($items)));
    }

    /**
     * How wide each of $count boxes is, as a mosaic on a four-column grid: rows of two wide boxes, then of
     * narrow, wide, narrow, in turn. Rows swap so none is left with one box (a box on its own fills the row).
     *
     * @return list<'wide'|'narrow'|'full'>
     */
    private static function mosaic(int $count): array
    {
        $sizes = [];

        for ($left = $count, $row = 0; $left > 0; $row++) {
            $take = $row % 2 === 0 ? 2 : 3;
            if ($left - $take === 1) {
                $take = $take === 2 ? 3 : 2;
            }
            $take = min($take, $left);

            array_push($sizes, ...match ($take) {
                1 => ['full'],
                2 => ['wide', 'wide'],
                3 => ['narrow', 'wide', 'narrow'],
            });
            $left -= $take;
        }

        return $sizes;
    }

    /** The key of the group with this label ("Contractor" gives "contractor"), or null. */
    public static function groupKey(string $label): ?string
    {
        foreach (self::SECTIONS as $section) {
            foreach ($section['items'] as $item) {
                if (isset($item['children']) && $item['label'] === $label) {
                    return $item['key'];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{key: string, label: string, icon: string, url: ?string, current: ?bool, children: list<array<string, mixed>>}
     */
    private static function resolve(array $item): array
    {
        $route = $item['route'] ?? null;

        return [
            'key' => $item['key'],
            'label' => $item['label'],
            'icon' => $item['icon'],
            'url' => $route ? route($route) : null,
            'current' => $route ? request()->routeIs($item['current'] ?? $route) : null,
            'children' => array_map(fn (array $child): array => self::resolve($child), $item['children'] ?? []),
        ];
    }
}
