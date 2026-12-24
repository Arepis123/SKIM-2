<?php

namespace App\Support;

use App\Models\ActivityLog;
use Illuminate\Database\Eloquent\Builder;

/**
 * Moves one row of an ordered set (a Configuration list, the CLAB systems, Home boxes) to a new place, by dragging it
 * or with Move up and Move down, and numbers the set again from 1 in its "sort_order" column. The move is in the
 * Activity Logs on the row moved, with its place before and after; the rows that shift with it are not.
 */
class SortOrder
{
    /**
     * @param  Builder  $rows  the whole set, already in its current order
     * @param  int  $position  the row's new place, counted from 0
     */
    public static function move(Builder $rows, int $id, int $position): void
    {
        $ids = $rows->pluck('id')->all();
        $from = array_search($id, $ids, true);

        if ($from === false) {
            return;
        }

        array_splice($ids, $from, 1);
        $to = max(0, min($position, count($ids)));
        array_splice($ids, $to, 0, [$id]);

        $model = $rows->getModel();

        foreach ($ids as $i => $rowId) {
            $model->newQuery()->whereKey($rowId)->where('sort_order', '!=', $i + 1)->update(['sort_order' => $i + 1]);
        }

        if ($to !== $from) {
            ActivityLog::recordFieldChange($model->newQuery()->findOrFail($id), 'sort_order', (string) ($from + 1), (string) ($to + 1));
        }
    }
}
