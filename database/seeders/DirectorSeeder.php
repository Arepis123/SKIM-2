<?php

namespace Database\Seeders;

use App\Models\Contractor;
use App\Support\PhoneNumber;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Sample directors for the prototype (fictional people, deterministic data).
 * Enterprises get a single owner, Sdn. Bhd. companies 2–4 directors and Bhd. (public) companies 3–5.
 * The person in charge, when also a director, is listed first.
 */
class DirectorSeeder extends Seeder
{
    private const NAMES = [
        'Ahmad Faizal bin Rahman', 'Nurul Huda binti Osman', 'Tan Wei Ming', 'Siti Aishah binti Yusof', 'Rajesh Kumar a/l Subramaniam',
        'Lim Chee Keong', 'Mohd Hafiz bin Abdullah', 'Nor Azlina binti Hamid', 'Wong Kar Wai', 'Kavitha Devi a/p Ramasamy',
        'Azman bin Ismail', 'Chong Mei Ling', 'Zulkifli bin Hassan', 'Farah Nadia binti Kamal', 'Muthu Samy a/l Krishnan',
        'Lee Siew Lan', 'Hasnah binti Ali', 'Goh Boon Huat', 'Kamarul Ariffin bin Zainal', 'Ng Pei Shan',
        'Shamsul Bahri bin Daud', 'Yap Kok Leong', 'Rosnah binti Mat Isa', 'Arumugam a/l Velu', 'Ong Siew Ping',
        'Faridah binti Hussin', 'Teoh Chin Hock', 'Ismail bin Salleh', 'Lau Hui Min', 'Suresh a/l Nair',
    ];

    public function run(): void
    {
        mt_srand(3031);

        foreach (Contractor::orderBy('id')->get() as $contractor) {
            $contractor->directors()->delete();

            $kind = match (true) {
                str_ends_with($contractor->name, 'Enterprise') => 'enterprise',
                str_ends_with($contractor->name, ' Bhd.') && ! str_ends_with($contractor->name, 'Sdn. Bhd.') => 'public',
                default => 'private',
            };

            $count = match ($kind) {
                'enterprise' => 1,
                'public' => mt_rand(3, 5),
                default => mt_rand(2, 4),
            };

            // The person in charge is the owner of an Enterprise, and often the managing director elsewhere.
            $pic = $this->fullName($contractor->pic_name);
            $people = collect(self::NAMES)->reject(fn ($n) => $n === $pic)->shuffle(mt_rand())->take($count)->values()->all();
            if ($kind === 'enterprise' || mt_rand(0, 1)) {
                $people[0] = $pic;
            }

            foreach ($people as $name) {
                $contractor->directors()->create([
                    'name' => $name,
                    'ic_no' => $this->icNumber(),
                    'nationality' => 'Malaysian',
                    'phone' => PhoneNumber::international(sprintf('01%d-%03d %04d', [2, 3, 4, 6, 7, 8, 9][mt_rand(0, 6)], mt_rand(100, 999), mt_rand(0, 9999))),
                    'email' => Str::of($name)->before(' bin')->before(' binti')->before(' a/')->lower()->replace(' ', '.')->append('@example.com'),
                ]);
            }
        }
    }

    /** Expand a short PIC name ("Zulkifli Hassan") to its full form in the pool ("Zulkifli bin Hassan"). */
    private function fullName(string $short): string
    {
        $key = fn (string $name) => preg_replace('/\s+(bin|binti|a\/l|a\/p)\s+/', ' ', $name);

        return collect(self::NAMES)->first(fn ($n) => str_starts_with($key($n), $short)) ?? $short;
    }

    /** Fictional MyKad number: YYMMDD-PB-####. */
    private function icNumber(): string
    {
        return sprintf('%02d%02d%02d-%02d-%04d', mt_rand(60, 92), mt_rand(1, 12), mt_rand(1, 28), mt_rand(1, 14), mt_rand(1, 9999));
    }
}
