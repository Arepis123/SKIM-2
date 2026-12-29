<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A candidate may have no recruiter: none of the legacy system's outsource workers has one, and staff now key
 * candidates in themselves (VDR > Candidates). So may the batch worker made from them.
 */
return new class extends Migration
{
    private const TABLES = ['vdr_biodata', 'vdr_batch_workers'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->unsignedBigInteger('recruiter_id')->nullable()->change());
        }
    }

    /** Required again: those without a recruiter get one called "Not recorded", added only if it is needed. */
    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (DB::table($name)->whereNull('recruiter_id')->exists()) {
                DB::table('recruiters')->insertOrIgnore(['name' => 'Not recorded', 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
                DB::table($name)->whereNull('recruiter_id')->update(['recruiter_id' => DB::table('recruiters')->where('name', 'Not recorded')->value('id')]);
            }

            Schema::table($name, fn (Blueprint $table) => $table->unsignedBigInteger('recruiter_id')->nullable(false)->change());
        }
    }
};
