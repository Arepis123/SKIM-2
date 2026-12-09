<?php

namespace Database\Seeders;

use App\Models\Contractor;
use Illuminate\Database\Seeder;

/** Sample HQ addresses and company emails for the prototype (fictional street addresses and emails, real city postcodes). */
class AddressSeeder extends Seeder
{
    /** A typical postcode for each city used by ContractorSeeder. */
    private const POSTCODES = [
        'Shah Alam' => '40150', 'Petaling Jaya' => '47301', 'Klang' => '41200', 'Subang Jaya' => '47500', 'Kajang' => '43000',
        'Cheras' => '56000', 'Kepong' => '52100', 'Setapak' => '53300', 'Bangsar' => '59100',
        'Johor Bahru' => '80300', 'Batu Pahat' => '83000', 'Muar' => '84000', 'Kluang' => '86000',
        'George Town' => '10200', 'Butterworth' => '12300', 'Bayan Lepas' => '11900',
        'Ipoh' => '30450', 'Taiping' => '34000', 'Teluk Intan' => '36000',
        'Seremban' => '70200', 'Nilai' => '71800', 'Port Dickson' => '71000',
        'Ayer Keroh' => '75450', 'Alor Gajah' => '78000',
        'Kuantan' => '25200', 'Temerloh' => '28000', 'Bentong' => '28700',
        'Alor Setar' => '05100', 'Sungai Petani' => '08000', 'Kulim' => '09000',
        'Kangar' => '01000', 'Arau' => '02600',
        'Kuala Terengganu' => '20400', 'Kemaman' => '24000',
        'Kota Bharu' => '15150', 'Pasir Mas' => '17000',
        'Presint 9' => '62250', 'Presint 15' => '62050',
    ];

    public function run(): void
    {
        mt_srand(4042);

        $streets = ['Jalan Perdana', 'Jalan Industri', 'Jalan Teknologi', 'Jalan Perniagaan', 'Jalan Saujana', 'Jalan Bunga Raya', 'Jalan Cempaka', 'Jalan Merdeka', 'Jalan Tun Razak', 'Jalan Sultan Ismail'];
        $areas = ['Taman Perindustrian', 'Taman Sri', 'Pusat Perniagaan', 'Taman Bukit', 'Kawasan Perindustrian', 'Taman Desa'];
        $areaNames = ['Maju', 'Indah', 'Jaya', 'Permai', 'Utama', 'Mewah', 'Setia', 'Damai'];

        foreach (Contractor::orderBy('id')->get() as $contractor) {
            $line1 = match (mt_rand(1, 3)) {
                1 => sprintf('No. %d, %s %d/%d', mt_rand(1, 88), $streets[mt_rand(0, 9)], mt_rand(1, 12), mt_rand(1, 9)),
                2 => sprintf('Lot %d, %s', mt_rand(1000, 9999), $streets[mt_rand(0, 9)]),
                default => sprintf('%d-%d, Blok %s, %s %d', mt_rand(1, 5), mt_rand(1, 20), chr(mt_rand(65, 70)), $streets[mt_rand(0, 9)], mt_rand(1, 20)),
            };

            $contractor->update([
                'address_line_1' => $line1,
                'address_line_2' => $areas[mt_rand(0, 5)].' '.$areaNames[mt_rand(0, 7)],
                'postcode' => self::POSTCODES[$contractor->hq_city] ?? null,
                // Fictional: every sample company uses the reserved example.com domain.
                'email' => str($contractor->name)->before(' Sdn')->before(' Bhd')->before(' Enterprise')->lower()->replaceMatches('/[^a-z0-9]+/', '')->append('@example.com')->value(),
            ]);
        }
    }
}
