<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A colour tag a user put on a record for themselves, as tags in the Mac's Finder: any number of colours on a record,
 * seen only by that user, as dots beside its number (x-tag-dots), and a filter on its list. Tagging changes nothing
 * on the record, so anyone who opens it may tag it, at any stage, and it is not in the activity log.
 */
class Tag extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    /** @var array<string, array{model: class-string<Model>, noun: string}> the records that can be tagged (each uses HasTags), and what one is called */
    public const TYPES = [
        'renewal' => ['model' => PermitRenewal::class, 'noun' => 'renewal'],
        'vdr_workorder' => ['model' => VdrWorkorder::class, 'noun' => 'workorder'],
        'local_transfer' => ['model' => LocalTransfer::class, 'noun' => 'transfer'],
        'outsource_renewal' => ['model' => OutsourceRenewal::class, 'noun' => 'renewal'],
    ];

    /** @var array<string, string> key => name, in Finder's order */
    public const COLORS = [
        'red' => 'Red', 'orange' => 'Orange', 'yellow' => 'Yellow', 'green' => 'Green', 'blue' => 'Blue', 'purple' => 'Purple', 'grey' => 'Grey',
    ];

    /**
     * The colours $user put on the record, in COLORS order.
     *
     * @return list<string>
     */
    public static function colorsOf(User $user, string $type, int $recordId): array
    {
        return self::byRecord($user, $type, [$recordId])[$recordId] ?? [];
    }

    /**
     * The colours $user put on each of the records (a list page's rows), in COLORS order; untagged ones left out.
     *
     * @param  iterable<int>  $recordIds
     * @return array<int, list<string>>
     */
    public static function byRecord(User $user, string $type, iterable $recordIds): array
    {
        return static::where('user_id', $user->id)->where('type', $type)->whereIn('record_id', collect($recordIds)->all())
            ->get(['record_id', 'color'])
            ->groupBy('record_id')
            ->map(fn ($tags): array => array_values(array_intersect(array_keys(self::COLORS), $tags->pluck('color')->all())))
            ->all();
    }

    /**
     * $user's colours on the record become $colors (COLORS keys): those ticked are added, those unticked taken off.
     *
     * @param  list<string>  $colors
     */
    public static function set(User $user, string $type, int $recordId, array $colors): void
    {
        $colors = array_values(array_intersect(array_keys(self::COLORS), $colors));
        $mine = static::where('user_id', $user->id)->where('type', $type)->where('record_id', $recordId);

        (clone $mine)->whereNotIn('color', $colors)->delete();
        $have = (clone $mine)->pluck('color')->all();
        foreach (array_diff($colors, $have) as $color) {
            static::create(['user_id' => $user->id, 'type' => $type, 'record_id' => $recordId, 'color' => $color]);
        }
    }

    /**
     * Takes $color off those of the records that $user tagged with it; how many it came off.
     *
     * @param  iterable<int>  $recordIds
     */
    public static function removeFrom(User $user, string $type, string $color, iterable $recordIds): int
    {
        return collect($recordIds)->chunk(1000)->sum(fn ($ids): int => static::where('user_id', $user->id)->where('type', $type)
            ->where('color', $color)->whereIn('record_id', $ids->all())->delete());
    }

    /**
     * The names of $colors, e.g. "Red, Blue".
     *
     * @param  list<string>  $colors
     */
    public static function names(array $colors): string
    {
        return implode(', ', array_map(fn (string $color): string => self::COLORS[$color] ?? $color, $colors));
    }
}
