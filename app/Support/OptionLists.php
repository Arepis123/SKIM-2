<?php

namespace App\Support;

use App\Models\ListOption;
use App\Models\Worker;
use Illuminate\Support\Facades\DB;

/**
 * The lists Super Admin keep in Configuration (their values are ListOption rows), by key. Each says where it shows in
 * Configuration ("area", a menu module), its name, what it is for, what one value is called, and the columns its
 * values are saved in: a value in use there is never renamed or deleted, only hidden from new choices.
 * A new list is added here once, with its starting values in a migration.
 *
 * A list may also have:
 *  - "code": records save a short code (max this many characters) and "value" is its name, so the name may change
 *    at any time but a code in use may not (work trades: "GW", General Worker);
 *  - "groups": each value counts as one of these, fixed once in use (a substatus counts a worker as Active or Inactive);
 *  - "locked": values SKIM's own code sets or looks for, with why: never renamed, regrouped, hidden or deleted;
 *  - "suggestions": only offered, staff may type their own, and nothing looks a record up by it: a value may be renamed
 *    even once records have it, and those records are renamed with it (special pass reasons).
 */
class OptionLists
{
    /** @var array<string, array{area: string, label: string, item: string, description: string, used_in: array<string, string>, code?: int, groups?: array<string, string>, group_label?: string, locked?: array<string, string>, suggestions?: bool}> */
    private const LISTS = [
        'special-pass-reasons' => [
            'area' => 'Contractor',
            'label' => 'Special Pass Reasons',
            'item' => 'reason',
            'description' => 'The reasons offered when applying for a special pass. Staff may still type a reason of their own.',
            'used_in' => ['special_pass_applications' => 'reason'],
            'suggestions' => true,
        ],
        'fomema-unfit-reasons' => [
            'area' => 'Renewal',
            'label' => 'FOMEMA Unfit Reasons',
            'item' => 'reason',
            'description' => 'The reasons offered when an outsource renewal worker is keyed in unfit by FOMEMA. Staff may still type a reason of their own.',
            'used_in' => ['outsource_renewal_workers' => 'fomema_unfit_reason'],
            'suggestions' => true,
        ],
        'nationalities' => [
            'area' => 'Labour',
            'label' => 'Nationalities',
            'item' => 'nationality',
            'description' => "The nationalities to choose from on a worker's details, and as the workers' country on a payment advice or receipt.",
            'used_in' => ['workers' => 'nationality', 'receipts' => 'country', 'payment_advices' => 'country'],
        ],
        'substatuses' => [
            'area' => 'Labour',
            'label' => 'Substatuses',
            'item' => 'substatus',
            'description' => "A worker's substatus, set in Labour > Change Status. Each counts the worker as Active or Inactive.",
            'used_in' => ['workers' => 'substatus'],
            'groups' => ['active' => 'Active', 'inactive' => 'Inactive'],
            'group_label' => 'Counts as',
            'locked' => [
                'Hired' => 'PLKS renewal and VDR set it.',
                'Permit Expired' => 'PLKS renewal and local transfer look for it.',
                Worker::RUNAWAY_SUBSTATUS => 'A police report sets it, and PLKS renewal asks the contractor about it.',
                Worker::CANCEL_PERMIT_SUBSTATUS => 'Labour > Change Status asks for it once a runaway worker\'s permit is cancelled.',
            ],
        ],
        'work-trades' => [
            'area' => 'Labour',
            'label' => 'Work Trades',
            'item' => 'trade',
            'description' => "CIDB construction trades: a worker's trade, and that of one in a VDR batch. Records keep the code, so a trade's name can change at any time.",
            'used_in' => ['worker_trades' => 'code', 'vdr_batch_workers' => 'trade'],
            'code' => 10,
        ],
        'banks' => [
            'area' => 'Labour',
            'label' => 'Banks',
            'item' => 'bank',
            'description' => "The banks to choose from for a worker's bank account.",
            'used_in' => ['worker_bank_accounts' => 'bank_name'],
        ],
        'passport-change-reasons' => [
            'area' => 'Labour',
            'label' => 'Passport Change Reasons',
            'item' => 'reason',
            'description' => "The reasons offered when a worker's new passport is keyed in. Staff may still type a reason of their own, or leave it blank.",
            'used_in' => ['worker_past_passports' => 'reason'],
            'suggestions' => true,
        ],
        'leave-reasons' => [
            'area' => 'Labour',
            'label' => 'Leave Reasons',
            'item' => 'reason',
            'description' => 'The reasons to choose from on a leave application, and to filter the applications by.',
            'used_in' => ['leave_applications' => 'reason'],
        ],
    ];

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::LISTS;
    }

    /** @return ?array<string, mixed> */
    public static function find(string $key): ?array
    {
        return self::LISTS[$key] ?? null;
    }

    /**
     * The values staff choose from, in order. A record's own value (or values, for a worker's bank accounts) stays a
     * choice on that record even once hidden.
     *
     * @param  string|list<?string>|null  $keep
     * @return list<string>
     */
    public static function values(string $key, string|array|null $keep = null): array
    {
        $values = ListOption::inList($key)->where('is_active', true)->pluck('value')->all();

        foreach ((array) $keep as $value) {
            if ($value !== null && $value !== '' && ! in_array($value, $values, true)) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /**
     * Every value, hidden ones too, in order: for filtering records, which may still have a hidden one.
     *
     * @return list<string>
     */
    public static function filterValues(string $key): array
    {
        return ListOption::inList($key)->pluck('value')->all();
    }

    /**
     * A coded list's choices, code => name, in order. A record's own code (or codes, for a worker's trades) stays a
     * choice on that record even once hidden (named by the list, or by its code if the list doesn't have it).
     *
     * @param  string|list<string>|null  $keep
     * @return array<string, string>
     */
    public static function codes(string $key, string|array|null $keep = null): array
    {
        $codes = ListOption::inList($key)->where('is_active', true)->pluck('value', 'code')->all();

        foreach ((array) $keep as $code) {
            if ($code !== null && $code !== '' && ! isset($codes[$code])) {
                $codes[$code] = self::names($key)[$code] ?? $code;
            }
        }

        return $codes;
    }

    /**
     * A coded list's names by code, hidden ones too: to show what a record's code means.
     *
     * @return array<string, string>
     */
    public static function names(string $key): array
    {
        return ListOption::inList($key)->pluck('value', 'code')->all();
    }

    /**
     * What each value counts as in a list with groups (a substatus => active or inactive), hidden ones too.
     *
     * @return array<string, string>
     */
    public static function groups(string $key): array
    {
        return ListOption::inList($key)->pluck('counts_as', 'value')->all();
    }

    /**
     * Each nationality's Cancel Permit fee, as "RM 750.00", hidden ones too (Configuration > Labour > Cancel Permit Fees):
     * what a contractor pays CLAB to cancel at JIM the permit of a runaway worker no longer with them.
     *
     * @return array<string, string>
     */
    public static function cancelPermitFees(): array
    {
        return ListOption::inList('nationalities')->whereNotNull('cancel_permit_fee')->pluck('cancel_permit_fee', 'value')
            ->map(fn (string $fee) => 'RM '.number_format((float) $fee, 2))
            ->all();
    }

    /** Why $value can't be changed (SKIM's own code sets or looks for it), or null. */
    public static function lockedBecause(string $key, string $value): ?string
    {
        return self::LISTS[$key]['locked'][$value] ?? null;
    }

    /**
     * How many records have each value (each code, in a coded list), in lower case: MySQL compares text without case.
     *
     * @return array<string, int>
     */
    public static function usage(string $key): array
    {
        $counts = [];

        foreach (self::LISTS[$key]['used_in'] ?? [] as $table => $column) {
            DB::table($table)->whereNotNull($column)->groupBy($column)
                ->selectRaw("{$column} as value, count(*) as total")
                ->get()
                ->each(function (object $row) use (&$counts): void {
                    $value = mb_strtolower($row->value);
                    $counts[$value] = ($counts[$value] ?? 0) + (int) $row->total;
                });
        }

        return $counts;
    }
}
