<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each user's order of a list's columns (Arrange, in the list's gear menu), kept on their account so it follows them
 * to any device: the list's key => its column keys in order. Null: every list in its default order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('table_columns')->nullable()->after('menu_layout');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('table_columns');
        });
    }
};
