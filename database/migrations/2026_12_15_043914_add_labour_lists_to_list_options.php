<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Worker substatuses, as SKIM had them in code: the ones that count a worker as Inactive. Grouping confirmed by
     * CLAB (6 Dec 2026).
     */
    private const SUBSTATUSES = [
        'Unknown', 'Registered', 'Accepted', 'Rejected', 'Available', 'M.I.P', 'Booked', 'Hired', 'Runaway', 'Com/Deported',
        'Death', 'Permit Expired', 'Passport Expired', 'Leave Without Notice', 'Leave With Notice', 'Unfit', 'Cancel Permit',
        'Eviction', 'Cancel Permit (6P)', 'PTM (Pekerja Tidak Masuk)', 'Rehiring', 'Rekalibrasi', 'Old Registered', 'Others',
        'Com-Runaway', 'Com-Unfit', 'Com-VDR', 'Renewal In-Progress', 'Unfit-Runaway', 'Runaway-VDR', 'Runaway-Rekab', 'Com-Repatriasi',
    ];

    private const INACTIVE = [
        'Rejected', 'Runaway', 'Com/Deported', 'Death', 'Leave Without Notice', 'Leave With Notice', 'Unfit', 'Cancel Permit',
        'Eviction', 'Cancel Permit (6P)', 'PTM (Pekerja Tidak Masuk)', 'Com-Runaway', 'Com-Unfit', 'Com-VDR', 'Unfit-Runaway',
        'Runaway-VDR', 'Runaway-Rekab', 'Com-Repatriasi',
    ];

    /** CIDB construction trades, code => name, as SKIM had them in code (a placeholder list until CLAB confirms it). */
    private const WORK_TRADES = [
        'GW' => 'General Worker', 'BL' => 'Bricklayer', 'BB' => 'Bar Bender', 'CP' => 'Carpenter', 'CC' => 'Concretor',
        'PL' => 'Plasterer', 'TL' => 'Tiler', 'PT' => 'Painter', 'SC' => 'Scaffolder', 'WD' => 'Welder', 'PB' => 'Plumber',
        'EW' => 'Electrical Wireman', 'MO' => 'Machine Operator',
    ];

    /** Banks for a worker's account: in legacy nearly all are MBSB, then CIMB; the rest are common for workers. */
    private const BANKS = ['MBSB Bank', 'CIMB Bank', 'Maybank', 'Bank Islam', 'Bank Rakyat', 'BSN', 'RHB Bank'];

    public function up(): void
    {
        Schema::table('list_options', function (Blueprint $table) {
            // A coded list (work trades): records save the code; "value" is its name.
            $table->string('code', 20)->nullable()->after('list');
            // A substatus: whether it counts the worker as active or inactive.
            $table->string('counts_as', 10)->nullable()->after('value');
            $table->unique(['list', 'code']);
        });

        $now = now();
        $rows = [];

        foreach (self::SUBSTATUSES as $i => $substatus) {
            $rows[] = ['list' => 'substatuses', 'code' => null, 'value' => $substatus, 'counts_as' => in_array($substatus, self::INACTIVE, true) ? 'inactive' : 'active', 'sort_order' => $i + 1];
        }

        foreach (array_keys(self::WORK_TRADES) as $i => $code) {
            $rows[] = ['list' => 'work-trades', 'code' => $code, 'value' => self::WORK_TRADES[$code], 'counts_as' => null, 'sort_order' => $i + 1];
        }

        foreach (self::BANKS as $i => $bank) {
            $rows[] = ['list' => 'banks', 'code' => null, 'value' => $bank, 'counts_as' => null, 'sort_order' => $i + 1];
        }

        DB::table('list_options')->insert(array_map(fn (array $row): array => $row + ['is_active' => true, 'created_at' => $now, 'updated_at' => $now], $rows));
    }

    public function down(): void
    {
        DB::table('list_options')->whereIn('list', ['substatuses', 'work-trades', 'banks'])->delete();

        Schema::table('list_options', function (Blueprint $table) {
            $table->dropUnique(['list', 'code']);
            $table->dropColumn(['code', 'counts_as']);
        });
    }
};
