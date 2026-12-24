<?php

namespace App\Models;

use Database\Factories\ListOptionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One value in a list Super Admin keep in Configuration, such as "Bangladesh" in Nationalities (App\Support\OptionLists).
 * Records save the value itself, so a value in use is never renamed or deleted: it is hidden (is_active false), and
 * the records that have it keep showing it.
 */
class ListOption extends Model
{
    /** @use HasFactory<ListOptionFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer', 'cancel_permit_fee' => 'decimal:2', 'visa_fee' => 'decimal:2', 'security_deposit' => 'decimal:2'];
    }

    /** The values of one list, in the order Super Admin set. */
    public function scopeInList(Builder $query, string $list): void
    {
        $query->where('list', $list)->orderBy('sort_order')->orderBy('id');
    }
}
