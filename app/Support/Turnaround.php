<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * How long applications took, from the day they were submitted to the day they were completed: VDR batches,
 * permit renewals and local transfers all keep both dates.
 */
class Turnaround
{
    /**
     * The average number of days the applications in $completed took, rounded, or null when there are none. They are
     * counted per pair of days in the database rather than loaded one by one: a busy year has thousands.
     */
    public static function averageDays(Builder $completed): ?int
    {
        $pairs = $completed->toBase()
            ->selectRaw('date(submitted_at) as submitted, date(completed_at) as completed, count(*) as applications')
            ->groupByRaw('date(submitted_at), date(completed_at)')
            ->get();

        if ($pairs->isEmpty()) {
            return null;
        }

        $days = $pairs->sum(fn (object $pair) => Carbon::parse($pair->submitted)->diffInDays(Carbon::parse($pair->completed)) * $pair->applications);

        return (int) round($days / $pairs->sum('applications'));
    }
}
