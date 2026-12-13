<?php

namespace App\Support;

use App\Models\User;

/**
 * The main menu, in one place. The sidebar and the Home boxes (Settings > Menu: Boxes) are both
 * built from it, so a new module is added here once.
 */
class Menu
{
    /**
     * An item has a route, children (a group, such as Contractor), or neither yet (a placeholder that
     * links to "#"). "can" is the gate the user must pass; "current" is the route pattern (or patterns) that
     * marks the item current, when it is wider than the route itself.
     */
    private const SECTIONS = [
        [
            'heading' => 'Main',
            'items' => [
                ['key' => 'home', 'label' => 'Home', 'icon' => 'house', 'route' => 'home', 'can' => 'staff'],
                ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'chart-column', 'route' => 'dashboard', 'can' => 'management'],
                ['key' => 'contractor', 'label' => 'Contractor', 'icon' => 'building', 'can' => 'staff', 'children' => [
                    ['key' => 'contractor-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'contractors.dashboard'],
                    ['key' => 'contractors', 'label' => 'All contractors', 'icon' => 'building', 'route' => 'contractors.index'],
                    ['key' => 'contractor-status', 'label' => 'Change Status', 'icon' => 'refresh-cw', 'route' => 'contractors.change-status'],
                ]],
                ['key' => 'labour', 'label' => 'Labour', 'icon' => 'users', 'can' => 'staff', 'children' => [
                    ['key' => 'labour-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'labour.dashboard'],
                    ['key' => 'labours', 'label' => 'All labours', 'icon' => 'users', 'route' => 'labour.workers'],
                    ['key' => 'labour-status', 'label' => 'Change Status', 'icon' => 'refresh-cw', 'route' => 'labour.change-status'],
                    ['key' => 'leave', 'label' => 'Leave application', 'icon' => 'calendar', 'route' => 'labour.leave'],
                ]],
                ['key' => 'local-transfer', 'label' => 'Local Transfer', 'icon' => 'arrow-left-right', 'can' => 'staff', 'children' => [
                    ['key' => 'local-transfer-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'local-transfers.dashboard'],
                    ['key' => 'local-transfers', 'label' => 'All local transfers', 'icon' => 'arrow-left-right', 'route' => 'local-transfers.index',
                        'current' => ['local-transfers.index', 'local-transfers.create', 'local-transfers.show']],
                ]],
                ['key' => 'vdr', 'label' => 'VDR', 'icon' => 'id-card-lanyard', 'can' => 'staff', 'children' => [
                    ['key' => 'vdr-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'vdr.dashboard'],
                    ['key' => 'vdr-workorders', 'label' => 'All VDRs', 'icon' => 'id-card-lanyard', 'route' => 'vdr.workorders.index',
                        'current' => ['vdr.workorders.*', 'vdr.batches.*']],
                    ['key' => 'vdr-quotas', 'label' => 'Quota', 'icon' => 'ticket', 'route' => 'vdr.quotas.index'],
                ]],
                ['key' => 'g1g3', 'label' => 'G1G3', 'icon' => 'id-card', 'can' => 'staff'],
                ['key' => 'renewal', 'label' => 'Renewal', 'icon' => 'repeat-2', 'can' => 'staff', 'children' => [
                    ['key' => 'renewal-dashboard', 'label' => 'Dashboard', 'icon' => 'layout-dashboard', 'route' => 'renewals.dashboard'],
                    ['key' => 'plks-renewals', 'label' => 'PLKS renewal', 'icon' => 'repeat-2', 'route' => 'renewals.index',
                        'current' => ['renewals.index', 'renewals.create', 'renewals.show']],
                ]],
                ['key' => 'finance', 'label' => 'Finance', 'icon' => 'wallet', 'can' => 'staff'],
            ],
        ],
        [
            'heading' => 'Super Admin',
            'can' => 'super-admin',
            'items' => [
                ['key' => 'report', 'label' => 'Report', 'icon' => 'file-text'],
                ['key' => 'configuration', 'label' => 'Configuration', 'icon' => 'cog'],
                ['key' => 'activity-logs', 'label' => 'Activity Logs', 'icon' => 'clipboard-list'],
                ['key' => 'users', 'label' => 'Users', 'icon' => 'user'],
            ],
        ],
    ];

    /**
     * Photos on the Home boxes, by menu key: public/images/boxes/<key>.jpg, a 1400px-wide web copy of the photo in
     * public/images. Each with the point to keep in view (CSS background-position) when a narrow box crops it.
     * A box without a photo keeps the teal box.
     */
    private const PHOTOS = [
        'dashboard' => '40% 45%',
        'contractor' => '50% 30%',
        'labour' => '74% 30%',
        'local-transfer' => '52% 55%',
        'vdr' => '45% 50%',
        'g1g3' => '55% 45%',
        'renewal' => '66% 35%',
        'finance' => '45% 65%',
        'report' => '76% 35%',
        'configuration' => '38% 35%',
        'activity-logs' => '50% 55%',
        'users' => '55% 72%',
    ];

    /**
     * The sections and items this user may see, with URLs and the current item worked out.
     *
     * @return list<array{heading: string, items: list<array{key: string, label: string, icon: string, url: ?string, current: ?bool, children: list<array<string, mixed>>}>}>
     */
    public static function for(User $user): array
    {
        $allowed = fn (array $entry): bool => ! isset($entry['can']) || $user->can($entry['can']);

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
     * A group's box opens the group on Home; Home itself has no box. The modules in Main are numbered
     * 1 to 9 ("shortcut"): pressing the number opens the box. Other sections and a group's pages are not.
     * Each box has a "size" in the mosaic (see mosaic()) and a "photo" (see PHOTOS), or none.
     *
     * @return array{group: ?array<string, mixed>, sections: list<array{heading: string, items: list<array<string, mixed>>}>}
     */
    public static function boxes(User $user, string $groupKey = ''): array
    {
        $sections = self::for($user);
        $group = collect($sections)->pluck('items')->flatten(1)
            ->first(fn (array $item): bool => $item['key'] === $groupKey && $item['children'] !== []);

        if ($group) {
            return ['group' => $group, 'sections' => [['heading' => $group['label'], 'items' => self::laidOut($group['children'])]]];
        }

        return ['group' => null, 'sections' => array_map(fn (array $section, int $index): array => [
            'heading' => $section['heading'],
            'items' => self::laidOut(collect($section['items'])
                ->reject(fn (array $item): bool => $item['key'] === 'home')
                ->map(fn (array $item): array => $item['children'] ? ['url' => route('home', ['group' => $item['key']])] + $item : $item)
                ->values()
                ->map(fn (array $item, int $position): array => $item + ['shortcut' => $index === 0 && $position < 9 ? (string) ($position + 1) : null])
                ->all()),
        ], $sections, array_keys($sections))];
    }

    /**
     * One section's boxes with their size in the mosaic and their photo.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private static function laidOut(array $items): array
    {
        return array_map(fn (array $item, string $size): array => $item + ['size' => $size, 'photo' => self::photo($item['key'])], $items, self::mosaic(count($items)));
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

    /** @return array{url: string, focus: string}|null the box's photo, "?v=" so browsers fetch a replaced one */
    private static function photo(string $key): ?array
    {
        $path = "images/boxes/{$key}.jpg";

        if (! isset(self::PHOTOS[$key]) || ! is_file(public_path($path))) {
            return null;
        }

        return ['url' => asset($path).'?v='.filemtime(public_path($path)), 'focus' => self::PHOTOS[$key]];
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
