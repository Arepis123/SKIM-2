<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Renewal > FOMEMA unfit reasons, offered when a worker is keyed in unfit: the conditions FOMEMA screens for. */
    private const STARTING_VALUES = [
        'Tuberculosis', 'HIV', 'Hepatitis B', 'Syphilis', 'Malaria', 'Leprosy', 'Drugs (opiates or cannabis)', 'Pregnancy',
        'Cancer', 'Epilepsy', 'Psychiatric illness', 'Hypertension', 'Heart disease', 'Kidney disease', 'Diabetes',
    ];

    public function up(): void
    {
        $now = now();

        DB::table('list_options')->insert(array_map(fn (string $value, int $i): array => [
            'list' => 'fomema-unfit-reasons',
            'value' => $value,
            'sort_order' => $i + 1,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], self::STARTING_VALUES, array_keys(self::STARTING_VALUES)));
    }

    public function down(): void
    {
        DB::table('list_options')->where('list', 'fomema-unfit-reasons')->delete();
    }
};
