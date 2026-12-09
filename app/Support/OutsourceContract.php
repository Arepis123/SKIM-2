<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * CLAB's contract placing outsourced workers with a contractor, who pays their salary through e-Salary: usually
 * 12 months, sometimes another length (6 months now and then). At its end the workers must be back with CLAB.
 * Made for an outsource local transfer (LocalTransfer) and for an outsource VDR batch (VdrBatch), from one run of
 * contract numbers; each worker on it has a WorkerContract.
 */
class OutsourceContract
{
    /** The usual length. */
    public const MONTHS = 12;

    /** The longest a contract may run. */
    public const MAX_MONTHS = 12;

    /** Tables holding contract numbers: a number is never given twice across them. */
    private const TABLES = ['local_transfers', 'vdr_batches'];

    /** The last day of a contract starting on $start and running $months months: a day less than the months. */
    public static function end(CarbonInterface $start, int $months = self::MONTHS): Carbon
    {
        return Carbon::instance($start)->copy()->addMonthsNoOverflow($months)->subDay();
    }

    /** "1 year", "6 months". */
    public static function periodLabel(?int $months): string
    {
        $months ??= self::MONTHS;

        return $months % 12 === 0 ? ($months / 12).' '.str('year')->plural($months / 12) : $months.' '.str('month')->plural($months);
    }

    /** "OSC-2612-00004": the next contract number for the month. */
    public static function nextNo(?CarbonInterface $on = null): string
    {
        $prefix = 'OSC-'.($on ?? now())->format('ym').'-';
        $last = collect(self::TABLES)->map(fn (string $table) => DB::table($table)->where('contract_no', 'like', $prefix.'%')->max('contract_no'))->filter()->max();
        $next = $last ? (int) substr($last, -5) + 1 : 1;

        return $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
    }
}
