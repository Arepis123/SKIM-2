<?php

namespace App\Support\Lists;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A list page with the gear menu, Export and Edit columns (App\Livewire\Concerns\ExportsList, ArrangesColumns): the
 * columns it offers, which each user picks and puts in order, and the records its tab, search and filters leave, in its
 * order. The page shows them a page at a time; Export (App\Jobs\ExportList) writes them all to a CSV file in the queue,
 * so both go by the same rules. Each list is a subclass, named in LISTS.
 */
abstract class ListDefinition
{
    /** @var list<class-string<ListDefinition>> every list with the gear menu */
    public const LISTS = [LocalTransferList::class, WorkerList::class, ContractorList::class, VdrList::class, PermitRenewalList::class, OutsourceRenewalList::class, PaymentAdviceList::class, ReceiptList::class];

    /** Its key in users.table_columns, and the start of its export files' names. */
    public const KEY = '';

    /** What it lists, for the bell and the activity log: "Local transfers". */
    public const TITLE = '';

    /** One of what it lists, counted: "transfer". */
    public const NOUN = '';

    /** Its plural, where Laravel's would be wrong: "payment advice" stays as it is there. */
    public const NOUN_PLURAL = null;

    /** The module whose users open the list, and so its exports. */
    public const MODULE = '';

    /** The list page's route. */
    public const ROUTE = '';

    /** @var class-string<Model> */
    public const MODEL = Model::class;

    /** The id column in query(). */
    public const ID = 'id';

    /** The column that always comes first: its heading. */
    public const FIRST = '';

    /** @var array<string, string> every column users may pick, in the order Edit columns offers them: key => heading */
    public const COLUMNS = [];

    /** @var list<string> the columns shown until a user picks their own, in order */
    public const DEFAULT_COLUMNS = [];

    /** @var array<string, string> a line under a column's name in Edit columns, where the name alone may not say enough */
    public const NOTES = [];

    /** @var list<string> columns of numbers: right-aligned */
    public const NUMERIC = [];

    /** @var array<string, string> columns users may sort by => database column */
    public const SORTABLE = [];

    /**
     * Every record the tab, search and filters leave, in the list's order.
     *
     * @param  array<string, mixed>  $filters  as the list page has them, with sortBy and sortDirection
     */
    abstract public static function query(array $filters, User $user): Builder;

    /** "1 transfer", "1,204 transfers". */
    public static function counted(int $count): string
    {
        return number_format($count).' '.($count !== 1 && static::NOUN_PLURAL ? static::NOUN_PLURAL : Str::plural(static::NOUN, $count));
    }

    /** The first column's value. */
    abstract public static function first(Model $record): string;

    /** A record's value in a column, as text: for the CSV file (dates as 2026-12-22), and for the page's plain columns (22 Dec 2026). Null when it has none. */
    abstract public static function value(Model $record, string $column, string $dateFormat = 'Y-m-d'): string|int|null;

    /**
     * What to load with each record for these columns.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    public static function relations(array $columns): array
    {
        return [];
    }

    /**
     * The records with these ids, keyed by id, with what the columns need.
     *
     * @param  iterable<int>  $ids
     * @param  list<string>  $columns
     */
    public static function load(iterable $ids, array $columns): Collection
    {
        return (static::MODEL)::with(static::relations($columns))->findMany(collect($ids)->all())->keyBy('id')->toBase();
    }

    /**
     * The columns shown, from the user's: a list may leave some out, on a tab say.
     *
     * @param  list<string>  $columns
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    public static function shown(array $columns, array $filters): array
    {
        return $columns;
    }

    /** @return class-string<ListDefinition>|null the list an export file's name starts with */
    public static function forKey(string $key): ?string
    {
        return collect(self::LISTS)->first(fn (string $list): bool => $list::KEY === $key);
    }
}
