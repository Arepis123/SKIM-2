<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A worker may have more than one work trade (the user, 22 Dec 2026; legacy keeps them comma separated, e.g. "FW1,GW").
 * Each trade is a row here, by its code; the trades are a set, with no main one. The trade each worker had moves here.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('worker_trades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->string('code', 10)->index();
            $table->timestamps();

            $table->unique(['worker_id', 'code']);
        });

        DB::table('worker_trades')->insertUsing(
            ['worker_id', 'code', 'created_at', 'updated_at'],
            DB::table('workers')->whereNotNull('work_trade')->where('work_trade', '!=', '')
                ->selectRaw('id, work_trade, ?, ?', [now(), now()]),
        );

        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn('work_trade');
        });
    }

    /**
     * Reverse the migrations. A worker keeps one trade, the first by code.
     */
    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->string('work_trade')->nullable()->after('kwsp_no');
        });

        DB::table('worker_trades')->groupBy('worker_id')->selectRaw('worker_id, min(code) as code')->orderBy('worker_id')
            ->chunk(1000, function ($trades): void {
                foreach ($trades as $trade) {
                    DB::table('workers')->where('id', $trade->worker_id)->update(['work_trade' => $trade->code]);
                }
            });

        Schema::dropIfExists('worker_trades');
    }
};
