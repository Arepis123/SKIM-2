<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Arrival batches of outsource workers (ArrivalBatch): the workers who entered Malaysia on one date are one batch, and
 * the batches are numbered in date order, the first date batch 1 (the user, 19 Dec 2026). Each outsource worker keeps
 * their batch's number. The batches already on record are numbered here, from the outsource workers' entry dates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('arrival_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('no')->unique();
            $table->date('entered_on')->unique();
            $table->timestamps();
        });

        Schema::table('workers', function (Blueprint $table) {
            $table->unsignedInteger('arrival_batch_no')->nullable()->after('entered_at')->index();
        });

        $dates = DB::table('workers')->where('type', 'outsource')->whereNotNull('entered_at')
            ->distinct()->orderBy('entered_at')->pluck('entered_at');

        foreach ($dates->values() as $index => $date) {
            DB::table('arrival_batches')->insert(['no' => $index + 1, 'entered_on' => $date, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('workers')->where('type', 'outsource')->where('entered_at', $date)->update(['arrival_batch_no' => $index + 1]);
        }
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropIndex(['arrival_batch_no']);
            $table->dropColumn('arrival_batch_no');
        });

        Schema::dropIfExists('arrival_batches');
    }
};
