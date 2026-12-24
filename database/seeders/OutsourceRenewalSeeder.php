<?php

namespace Database\Seeders;

use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\OutsourceRenewal;
use App\Models\User;
use App\Models\Worker;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

/**
 * An outsource renewal of a bigger arrival batch, its workers with several contractors and CLAB, for trying FOMEMA and
 * payment requests a contractor at a time. Takes the due batch whose permits end last (OutsourceRenewal::dueBatches()),
 * adds WORKERS new outsource workers of its main nationality who entered with it, spread over CONTRACTORS active
 * contractors and CLAB, then opens the renewal as a draft for every due worker of that nationality in the batch. Adds to
 * what there is: nothing is taken out, so it can run on a database in use, a batch a run.
 * php artisan db:seed --class=OutsourceRenewalSeeder
 */
class OutsourceRenewalSeeder extends Seeder
{
    /** How many new workers each contractor gets, in order; CLAB's last. */
    private const SPREAD = [7, 6, 4, 3, 2];

    private const CLAB_WORKERS = 2;

    public function run(): void
    {
        mt_srand(2312);
        $batch = OutsourceRenewal::dueBatches()->sortByDesc(fn (array $batch) => $batch['ends_on']?->timestamp ?? 0)->first();
        if (! $batch) {
            $this->command?->warn('No arrival batch is due for renewal now.');

            return;
        }

        $due = OutsourceRenewal::dueWorkers()->where('workers.arrival_batch_no', $batch['no'])->get();
        $nationality = $due->countBy('nationality')->sortDesc()->keys()->first();
        $names = ContractorRecordsSeeder::WORKERS[$nationality] ?? ContractorRecordsSeeder::WORKERS['Bangladesh'];
        $contractors = Contractor::where('status', 'active')->where('membership_status', 'active')->orderBy('id')->get()
            ->sortBy(fn () => mt_rand())->take(count(self::SPREAD))->values();
        $by = User::all()->first(fn (User $user) => ! $user->isSuperAdmin() && $user->canEdit('renewal'))
            ?? User::where('role', User::ROLE_SUPER_ADMIN)->firstOrFail();

        $renewals = ActivityLog::withoutRecording(function () use ($batch, $nationality, $names, $contractors, $by) {
            $used = Worker::pluck('name')->flip()->all();
            foreach ([...$contractors->map(fn (Contractor $c, int $i) => [$c, self::SPREAD[$i]]), [Contractor::clab(), self::CLAB_WORKERS]] as [$contractor, $count]) {
                $this->addWorkers($contractor, $count, $batch, $nationality, $names, $used);
            }

            return OutsourceRenewal::open($by, today(), $batch['no'], OutsourceRenewal::dueWorkers()
                ->where('workers.arrival_batch_no', $batch['no'])->where('workers.nationality', $nationality)->get());
        });

        foreach ($renewals as $renewal) {
            $this->command?->info("Outsource renewal {$renewal->workorder_no}: {$renewal->workers_count} {$nationality} workers of {$renewal->batchLabel()}, "
                .$renewal->workers()->get()->map->contractorName()->unique()->count().' contractors (CLAB included).');
        }
    }

    /**
     * $count new outsource workers of $nationality with $contractor, who entered with $batch: their permits end with
     * the batch's.
     *
     * @param  array{no: int, entered_on: CarbonInterface, due: int, ends_on: ?CarbonInterface}  $batch
     * @param  array{0: list<string>, 1: list<string>}  $names  given names and family names
     * @param  array<string, mixed>  $used  names taken
     * @return Collection<int, Worker>
     */
    private function addWorkers(Contractor $contractor, int $count, array $batch, string $nationality, array $names, array &$used): Collection
    {
        [$given, $family] = $names;
        $workers = collect();

        for ($i = 0; $i < $count; $i++) {
            $tries = 0;
            do {
                $name = $given[mt_rand(0, count($given) - 1)].' '.$family[mt_rand(0, count($family) - 1)].(++$tries > 20 ? ' '.chr(mt_rand(65, 90)) : '');
            } while (isset($used[$name]));
            $used[$name] = true;

            $workers->push($contractor->workerRecords()->create([
                'name' => $name,
                'passport_no' => chr(mt_rand(65, 90)).sprintf('%07d', mt_rand(0, 9999999)),
                'permit_no' => sprintf('EP%06d%09d%s%02d', mt_rand(0, 999999), mt_rand(0, 999999999), chr(mt_rand(65, 90)), mt_rand(0, 99)),
                'passport_expires_at' => today()->addDays(mt_rand(400, 2400))->toDateString(),
                'date_of_birth' => today()->subYears(mt_rand(22, 45))->subDays(mt_rand(0, 364))->toDateString(),
                'nationality' => $nationality,
                'type' => 'outsource',
                'entered_at' => $batch['entered_on']->toDateString(),
                'permit_expires_at' => ($batch['ends_on'] ?? today()->addMonths(2))->toDateString(),
                'created_at' => $batch['entered_on']->copy()->addDays(mt_rand(1, 20)),
            ]));
        }

        $contractor->increment('workers', $count);

        return $workers;
    }
}
