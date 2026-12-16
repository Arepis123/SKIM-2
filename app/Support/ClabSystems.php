<?php

namespace App\Support;

use App\Models\ClabSystem;
use App\Models\HomeBox;

/**
 * CLAB's systems, introduced to staff in the carousel beside the sign-in form (components/clab-systems). Super Admin
 * keep them in Configuration > Sign-in page (ClabSystem): their order, which are shown, and each one's name,
 * description, web address (its "Go to" button) and screenshot. SKIM shows its own Home boxes instead of a screenshot,
 * and no button: staff are signing in to it.
 */
class ClabSystems
{
    /** SKIM's slide: a few of its Home boxes, wide ones first, as the Home mosaic has them. */
    private const SKIM_BOXES = [
        ['key' => 'contractor', 'label' => 'Contractor', 'icon' => 'building', 'size' => 'wide'],
        ['key' => 'labour', 'label' => 'Labour', 'icon' => 'users', 'size' => 'wide'],
        ['key' => 'local-transfer', 'label' => 'Local Transfer', 'icon' => 'handshake', 'size' => 'narrow'],
        ['key' => 'vdr', 'label' => 'VDR', 'icon' => 'id-card-lanyard', 'size' => 'narrow'],
        ['key' => 'renewal', 'label' => 'Renewal', 'icon' => 'repeat-2', 'size' => 'narrow'],
        ['key' => 'finance', 'label' => 'Finance', 'icon' => 'wallet', 'size' => 'narrow'],
    ];

    /**
     * The systems shown, in order, numbered from 1.
     *
     * @return list<array{number: int, name: string, description: string, url: ?string, image: ?string, is_skim: bool}>
     */
    public static function all(): array
    {
        return ClabSystem::ordered()->where('is_visible', true)->get()
            ->values()
            ->map(fn (ClabSystem $system, int $i): array => [
                'number' => $i + 1,
                'name' => $system->name,
                'description' => $system->description,
                'url' => $system->is_skim ? null : $system->url,
                'image' => $system->is_skim ? null : $system->screenshotUrl(),
                'is_skim' => $system->is_skim,
            ])
            ->all();
    }

    /** @return list<array{label: string, icon: string, size: string, photo: ?array{url: string, focus: string}}> the photos as Home has them (HomeBox) */
    public static function skimBoxes(): array
    {
        $settings = HomeBox::whereIn('key', array_column(self::SKIM_BOXES, 'key'))->get()->keyBy('key');

        return collect(self::SKIM_BOXES)->map(fn (array $box): array => [
            'label' => $box['label'],
            'icon' => $box['icon'],
            'size' => $box['size'],
            'photo' => $settings->get($box['key'])?->boxPhoto(),
        ])->all();
    }
}
