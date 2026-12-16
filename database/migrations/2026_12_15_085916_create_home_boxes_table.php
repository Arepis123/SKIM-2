<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The Home boxes as SKIM had them in code: menu order, the photo in public/images/boxes with the point kept in view,
     * and the number keys staff had (Contractor 1 to Finance 7). Dashboard, a box for Super Admin only, takes 8.
     * Menu key => [number key, photo focus].
     */
    private const STARTING_BOXES = [
        'dashboard' => [8, '40% 45%'],
        'contractor' => [1, '50% 30%'],
        'labour' => [2, '74% 30%'],
        'local-transfer' => [3, '52% 55%'],
        'vdr' => [4, '45% 50%'],
        'g1g3' => [5, '55% 45%'],
        'renewal' => [6, '66% 35%'],
        'finance' => [7, '45% 65%'],
        'report' => [null, '76% 35%'],
        'configuration' => [null, '38% 35%'],
        'activity-logs' => [null, '50% 55%'],
        'users' => [null, '55% 72%'],
    ];

    public function up(): void
    {
        Schema::create('home_boxes', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->unsignedTinyInteger('shortcut')->nullable()->unique();
            $table->string('photo')->nullable();
            $table->string('photo_focus', 20)->nullable();
            $table->timestamps();
        });

        $now = now();
        $order = 0;

        foreach (self::STARTING_BOXES as $key => [$shortcut, $focus]) {
            DB::table('home_boxes')->insert([
                'key' => $key,
                'sort_order' => ++$order,
                'shortcut' => $shortcut,
                'photo' => "images/boxes/{$key}.jpg",
                'photo_focus' => $focus,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('home_boxes');
    }
};
