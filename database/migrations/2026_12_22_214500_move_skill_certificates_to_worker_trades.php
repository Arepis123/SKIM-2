<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each work trade has its own skill certificate (SKK): the date accredited and the certificate no. (the user, 22 Dec
 * 2026). A worker's certificate moves to the trade its no. names (SKK/GW/2026/00012 is for GW), or else to their first
 * trade by code. A worker with a certificate but no trade has nowhere to keep it.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('worker_trades', function (Blueprint $table) {
            $table->date('accredited_at')->nullable()->after('code');
            $table->string('certificate_no', 40)->nullable()->after('accredited_at');
        });

        DB::table('workers')->where(fn ($q) => $q->whereNotNull('scc_ref_no')->orWhereNotNull('scc_accredited_at'))
            ->select('id', 'scc_ref_no', 'scc_accredited_at')->orderBy('id')
            ->chunk(1000, function ($workers): void {
                $trades = DB::table('worker_trades')->whereIn('worker_id', $workers->pluck('id'))->orderBy('code')->get()->groupBy('worker_id');

                foreach ($workers as $worker) {
                    $codes = $trades->get($worker->id)?->pluck('code');
                    if (! $codes) {
                        continue;
                    }

                    $named = array_map('strtoupper', explode('/', (string) $worker->scc_ref_no));
                    $code = $codes->first(fn (string $code) => in_array($code, $named, true)) ?? $codes->first();

                    DB::table('worker_trades')->where('worker_id', $worker->id)->where('code', $code)
                        ->update(['accredited_at' => $worker->scc_accredited_at, 'certificate_no' => $worker->scc_ref_no]);
                }
            });

        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn(['scc_accredited_at', 'scc_ref_no']);
        });
    }

    /**
     * Reverse the migrations. A worker keeps one certificate: their first accredited trade's.
     */
    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->date('scc_accredited_at')->nullable()->after('kwsp_no');
            $table->string('scc_ref_no')->nullable()->after('scc_accredited_at');
        });

        DB::table('worker_trades')->where(fn ($q) => $q->whereNotNull('certificate_no')->orWhereNotNull('accredited_at'))
            ->orderBy('worker_id')->orderBy('code')
            ->chunk(1000, function ($trades): void {
                foreach ($trades as $trade) {
                    DB::table('workers')->where('id', $trade->worker_id)->whereNull('scc_ref_no')->whereNull('scc_accredited_at')
                        ->update(['scc_accredited_at' => $trade->accredited_at, 'scc_ref_no' => $trade->certificate_no]);
                }
            });

        Schema::table('worker_trades', function (Blueprint $table) {
            $table->dropColumn(['accredited_at', 'certificate_no']);
        });
    }
};
