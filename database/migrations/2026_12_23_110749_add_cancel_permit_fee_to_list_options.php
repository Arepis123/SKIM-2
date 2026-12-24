<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each nationality's Cancel Permit fee: what a contractor pays CLAB to cancel the permit at JIM of a runaway worker who
 * is no longer with them (the user, 23 Dec 2026). Kept in Configuration > Labour > Cancel Permit Fees, starting from
 * legacy's last rates per worker (pmt_receipt_new.jim_amount_cp / no_of_fcl, to Feb 2024). Laos had none.
 */
return new class extends Migration
{
    private const LEGACY_FEES = [
        'Indonesia' => 250, 'Thailand' => 250, 'Cambodia' => 250,
        'Bangladesh' => 500,
        'India' => 750, 'Myanmar' => 750, 'Nepal' => 750, 'Pakistan' => 750, 'Sri Lanka' => 750,
        'Philippines' => 1000,
        'Vietnam' => 1500, 'China' => 1500,
    ];

    public function up(): void
    {
        Schema::table('list_options', function (Blueprint $table) {
            $table->decimal('cancel_permit_fee', 8, 2)->nullable()->after('counts_as');
        });

        foreach (self::LEGACY_FEES as $nationality => $fee) {
            DB::table('list_options')->where('list', 'nationalities')->where('value', $nationality)->update(['cancel_permit_fee' => $fee]);
        }
    }

    public function down(): void
    {
        Schema::table('list_options', function (Blueprint $table) {
            $table->dropColumn('cancel_permit_fee');
        });
    }
};
