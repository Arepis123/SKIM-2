<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Configuration > Labour > Recruiters: a hidden recruiter is no longer offered on a worker's details; the records
     * that have it keep it.
     */
    public function up(): void
    {
        Schema::table('recruiters', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('country');
        });
    }

    public function down(): void
    {
        Schema::table('recruiters', function (Blueprint $table) {
            $table->dropColumn('is_active');
        });
    }
};
