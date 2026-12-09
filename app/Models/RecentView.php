<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/** A contractor or labour a user opened: the search shows the latest few when nothing is typed. */
class RecentView extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public const KEEP = 20;

    public const TYPES = ['contractor' => Contractor::class, 'worker' => Worker::class];

    protected function casts(): array
    {
        return ['viewed_at' => 'datetime'];
    }

    public static function record(User $user, string $type, int $id): void
    {
        static::updateOrCreate(['user_id' => $user->id, 'type' => $type, 'record_id' => $id], ['viewed_at' => now()]);

        // Keep the list short.
        static::where('user_id', $user->id)
            ->whereNotIn('id', static::where('user_id', $user->id)->latest('viewed_at')->limit(self::KEEP)->pluck('id'))
            ->delete();
    }

    /**
     * The user's latest views, newest first, as the records themselves (deleted ones left out).
     *
     * @return Collection<int, Contractor|Worker>
     */
    public static function latestFor(User $user, int $limit = 5): Collection
    {
        $views = static::where('user_id', $user->id)->latest('viewed_at')->latest('id')->limit($limit)->get();
        $records = $views->groupBy('type')->map(fn ($group, $type) => self::TYPES[$type]::query()
            ->when($type === 'worker', fn ($q) => $q->with('contractor:id,name'))
            ->findMany($group->pluck('record_id'))->keyBy('id'));

        return $views->map(fn ($view) => $records[$view->type][$view->record_id] ?? null)->filter()->values();
    }
}
