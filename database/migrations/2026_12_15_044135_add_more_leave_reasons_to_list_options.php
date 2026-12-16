<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Five more leave reasons from CLAB (15 Dec 2026), translated from the Malay they were given in. */
    private const NEW_VALUES = [
        'Employer submitted the application late', // Majikan lewat hantar permohonan
        'FOMEMA appeal', // Rayuan FOMEMA
        'Passport renewal at the embassy or lost passport', // Pembaharuan pasport di kedutaan / hilang pasport
        'Worker on leave', // Pekerja bercuti
        'Company financial problems', // Masalah kewangan syarikat
    ];

    /** Adds them just before "Others" (which stays last), or at the end if there is no "Others". */
    public function up(): void
    {
        $reasons = DB::table('list_options')->where('list', 'leave-reasons');
        $existing = array_map('mb_strtolower', (clone $reasons)->pluck('value')->all());
        $values = array_values(array_filter(self::NEW_VALUES, fn (string $value): bool => ! in_array(mb_strtolower($value), $existing, true)));

        if ($values === []) {
            return;
        }

        $others = (clone $reasons)->where('value', 'Others')->value('sort_order');
        $start = $others ?? ((clone $reasons)->max('sort_order') ?? 0) + 1;

        if ($others !== null) {
            (clone $reasons)->where('sort_order', '>=', $start)->increment('sort_order', count($values));
        }

        $now = now();

        DB::table('list_options')->insert(array_map(fn (string $value, int $i): array => [
            'list' => 'leave-reasons',
            'value' => $value,
            'sort_order' => $start + $i,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], $values, array_keys($values)));
    }

    public function down(): void
    {
        DB::table('list_options')->where('list', 'leave-reasons')->whereIn('value', self::NEW_VALUES)->delete();
    }
};
