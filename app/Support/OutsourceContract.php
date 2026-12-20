<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * CLAB's contract placing outsourced workers with a contractor, who pays their salary through e-Salary: usually
 * 12 months, sometimes another length (6 months now and then). At its end the workers must be back with CLAB.
 * Made for an outsource local transfer (LocalTransfer), an outsource VDR batch (VdrBatch) and the workers an
 * outsource renewal (OutsourceRenewal) renewed; each worker on it has a WorkerContract. A contract has no number,
 * in the legacy system either.
 */
class OutsourceContract
{
    /** The usual length. */
    public const MONTHS = 12;

    /** The longest a contract may run. */
    public const MAX_MONTHS = 12;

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
}
