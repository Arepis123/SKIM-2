<?php

namespace Database\Seeders;

use App\Models\Contractor;
use Illuminate\Database\Seeder;

/** Sample CIDB categories and specializations (deterministic). Each contractor gets 1–3 categories, 1–2 specializations in each. */
class CidbSeeder extends Seeder
{
    public function run(): void
    {
        mt_srand(5053);

        $byCategory = collect(array_keys(config('cidb.specializations')))->groupBy(fn ($code) => Contractor::categoryOf($code));

        foreach (Contractor::orderBy('id')->get() as $contractor) {
            $categories = $byCategory->keys()->shuffle(mt_rand())->take(mt_rand(1, 3));

            $codes = $categories->flatMap(fn ($cat) => $byCategory[$cat]->shuffle(mt_rand())->take(mt_rand(1, 2)))->values()->all();

            $contractor->update(['cidb_specializations' => $codes]);
        }
    }
}
