<?php

namespace App\Models\Concerns;

use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * A record users tag with colours for themselves (Tag): its key in Tag::TYPES, and the filter on its list.
 */
trait HasTags
{
    /** Its Tag::TYPES key, e.g. "renewal". */
    public static function tagType(): string
    {
        return array_search(static::class, array_map(fn (array $type): string => $type['model'], Tag::TYPES), true);
    }

    /** The records $user tagged with $color (a Tag::COLORS key) for themselves. */
    public function scopeTaggedBy(Builder $query, User $user, string $color): Builder
    {
        return $query->whereIn($query->qualifyColumn($this->getKeyName()), Tag::where('user_id', $user->id)->where('type', static::tagType())->where('color', $color)->select('record_id'));
    }
}
