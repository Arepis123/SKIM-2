<?php

namespace Database\Seeders;

use App\Models\Contractor;
use App\Models\LocalTransfer;
use App\Models\PermitRenewal;
use App\Models\VdrApplication;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * 12 months of VDR, permit renewal and local transfer applications for the Management dashboard.
 * Older applications are finished; recent ones are spread across the in-progress stages.
 */
class OperationsSeeder extends Seeder
{
    private const NATIONALITIES = ['Indonesia' => 34, 'Bangladesh' => 26, 'Nepal' => 16, 'Myanmar' => 12, 'India' => 7, 'Vietnam' => 5];

    /** Running number per prefix and month, e.g. VDR-2612-00007. */
    private array $sequence = [];

    public function run(): void
    {
        $contractors = Contractor::whereIn('status', ['active', 'suspended'])->pluck('id')->all();
        $active = Contractor::where('status', 'active')->pluck('id')->all();
        $start = today()->subMonths(12)->startOfMonth();

        for ($month = $start->copy(); $month->lte(today()); $month->addMonth()) {
            // Gentle growth over the year, so the trend lines have a shape.
            $growth = 1 + $start->diffInMonths($month) / 24;

            foreach (range(1, (int) (mt_rand(14, 24) * $growth)) as $_) {
                $at = $this->dayIn($month);
                [$status, $done] = $this->progress($at, [24, 70], ['submitted' => 10, 'visa_approved' => 35, 'arrived' => 70]);
                VdrApplication::create([
                    'contractor_id' => $active[array_rand($active)],
                    'reference_no' => $this->reference('VDR', $at),
                    'workers_count' => mt_rand(2, 30),
                    'nationality' => $this->nationality(),
                    'status' => $status, 'submitted_at' => $at, 'completed_at' => $done,
                ]);
            }

            foreach (range(1, (int) (mt_rand(24, 38) * $growth)) as $_) {
                $at = $this->dayIn($month);
                [$status, $done] = $this->progress($at, [5, 21], ['submitted' => 3, 'processing' => 21]);
                PermitRenewal::create([
                    'contractor_id' => $contractors[array_rand($contractors)],
                    'reference_no' => $this->reference('REN', $at),
                    'workers_count' => mt_rand(1, 40),
                    'status' => $status, 'submitted_at' => $at, 'completed_at' => $done,
                ]);
            }

            foreach (range(1, (int) (mt_rand(6, 12) * $growth)) as $_) {
                $at = $this->dayIn($month);
                [$status, $done] = $this->progress($at, [4, 14], ['requested' => 4, 'approved' => 14]);
                [$from, $to] = array_map(fn ($k) => $active[$k], array_rand($active, 2));
                LocalTransfer::create([
                    'from_contractor_id' => $from, 'to_contractor_id' => $to,
                    'reference_no' => $this->reference('LT', $at),
                    'workers_count' => mt_rand(1, 8),
                    'status' => $status === 'submitted' ? 'requested' : $status, 'submitted_at' => $at, 'completed_at' => $done,
                ]);
            }
        }
    }

    private function reference(string $prefix, Carbon $at): string
    {
        $key = $prefix.'-'.$at->format('ym');
        $this->sequence[$key] = ($this->sequence[$key] ?? 0) + 1;

        return $key.'-'.str_pad((string) $this->sequence[$key], 5, '0', STR_PAD_LEFT);
    }

    /** A random weekday in the month, never in the future. */
    private function dayIn(Carbon $month): Carbon
    {
        $last = $month->isSameMonth(today()) ? today()->day : $month->daysInMonth;
        $day = $month->copy()->day(mt_rand(1, $last));

        return $day->isWeekend() && $day->copy()->previousWeekday()->isSameMonth($month) ? $day->previousWeekday() : $day;
    }

    /**
     * Status and completion date for an application submitted on $at.
     * It takes $turnaround[0]–[1] days; until then its stage follows $stages (stage => up to N days old).
     * About 1 in 25 is rejected.
     */
    private function progress(Carbon $at, array $turnaround, array $stages): array
    {
        if (mt_rand(1, 25) === 1) {
            return ['rejected', $at->copy()->addDays(mt_rand(3, 20))->min(today())];
        }

        $done = $at->copy()->addDays(mt_rand(...$turnaround));
        if ($done->lte(today())) {
            return ['completed', $done];
        }

        $age = $at->diffInDays(today());
        foreach ($stages as $stage => $upTo) {
            if ($age <= $upTo) {
                return [$stage, null];
            }
        }

        return [array_key_last($stages), null];
    }

    private function nationality(): string
    {
        $roll = mt_rand(1, array_sum(self::NATIONALITIES));
        foreach (self::NATIONALITIES as $country => $weight) {
            if (($roll -= $weight) <= 0) {
                return $country;
            }
        }

        return 'Indonesia';
    }
}
