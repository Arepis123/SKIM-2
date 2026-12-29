<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Labour > Passport change reasons, offered when a worker's new passport is keyed in. */
    private const STARTING_VALUES = ['Passport expired', 'Passport expiring soon', 'Passport lost', 'Passport stolen', 'Passport damaged', 'Pages full', 'Details corrected by the embassy'];

    public function up(): void
    {
        $now = now();

        DB::table('list_options')->insert(array_map(fn (string $value, int $i): array => [
            'list' => 'passport-change-reasons',
            'value' => $value,
            'sort_order' => $i + 1,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], self::STARTING_VALUES, array_keys(self::STARTING_VALUES)));
    }

    public function down(): void
    {
        DB::table('list_options')->where('list', 'passport-change-reasons')->delete();
    }
};
