<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Labour > Leave reasons, kept in Configuration from now on; these are the reasons CLAB confirmed on 6 Dec 2026. */
    private const STARTING_VALUES = ['Annual home leave', 'Family emergency', 'Death in the family', 'Wedding', 'Medical treatment', 'Others'];

    public function up(): void
    {
        $now = now();

        DB::table('list_options')->insert(array_map(fn (string $value, int $i): array => [
            'list' => 'leave-reasons',
            'value' => $value,
            'sort_order' => $i + 1,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], self::STARTING_VALUES, array_keys(self::STARTING_VALUES)));
    }

    public function down(): void
    {
        DB::table('list_options')->where('list', 'leave-reasons')->delete();
    }
};
