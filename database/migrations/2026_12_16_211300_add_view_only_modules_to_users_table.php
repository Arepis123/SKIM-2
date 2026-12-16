<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The modules a user opens but may only view (Super Admin > Users): they see everything there but can't add,
     * change or delete anything. Null or empty: they may change every module they open.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('view_only_modules')->nullable()->after('modules');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('view_only_modules');
        });
    }
};
