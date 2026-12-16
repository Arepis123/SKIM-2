<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The lists Super Admin keep in Configuration (App\Support\OptionLists), starting with the values SKIM had in code.
     */
    private const STARTING_VALUES = [
        'nationalities' => [
            'Bangladesh', 'Cambodia', 'India', 'Indonesia', 'Kazakhstan', 'Laos', 'Myanmar', 'Nepal',
            'Pakistan', 'Philippines', 'Sri Lanka', 'Thailand', 'Turkmenistan', 'Uzbekistan', 'Vietnam',
        ],
        'special-pass-reasons' => [
            'Pending repatriation', 'Change of employer', 'Pending permit renewal', 'Court proceedings', 'Medical treatment',
        ],
    ];

    public function up(): void
    {
        Schema::create('list_options', function (Blueprint $table) {
            $table->id();
            $table->string('list', 40);
            $table->string('value', 100);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['list', 'value']);
            $table->index(['list', 'sort_order']);
        });

        $now = now();

        foreach (self::STARTING_VALUES as $list => $values) {
            DB::table('list_options')->insert(array_map(fn (string $value, int $i): array => [
                'list' => $list,
                'value' => $value,
                'sort_order' => $i + 1,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ], $values, array_keys($values)));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('list_options');
    }
};
