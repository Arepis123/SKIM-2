<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Moves one row of an ordered set (a Configuration list, the CLAB systems) to a new place, by dragging it or with
 * Move up and Move down, and numbers the set again from 1 in its "sort_order" column.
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
        array_splice($ids, max(0, min($position, count($ids))), 0, [$id]);

        $model = $rows->getModel();

        foreach ($ids as $i => $rowId) {
            $model->newQuery()->whereKey($rowId)->where('sort_order', '!=', $i + 1)->update(['sort_order' => $i + 1]);
        }
    }
}
