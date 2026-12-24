<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The CEO's Approval requests box (App\Support\Menu) goes right after Dashboard on Home, the boxes after it moving one
 * place on. It has no photo (the teal box) and no number key; Super Admin can change both in Configuration > Home > Boxes.
 */
return new class extends Migration
{
    public function up(): void
    {
        $after = (int) DB::table('home_boxes')->where('key', 'dashboard')->value('sort_order');

        DB::table('home_boxes')->where('key', '!=', 'approval-requests')->where('sort_order', '>', $after)->increment('sort_order');

        $box = ['sort_order' => $after + 1, 'updated_at' => now()];
        if (DB::table('home_boxes')->where('key', 'approval-requests')->exists()) {
            DB::table('home_boxes')->where('key', 'approval-requests')->update($box);
        } else {
            DB::table('home_boxes')->insert($box + ['key' => 'approval-requests', 'created_at' => now()]);
        }
    }

    public function down(): void
    {
        DB::table('home_boxes')->where('key', 'approval-requests')->delete();
    }
};
