<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What JIM charges by the worker's nationality, for a receipt's amounts (App\Support\ReceiptFees): the visa fee, and the
 * security deposit an Insurance Guarantee stands in for (its premium is a percentage of it). Kept in Configuration >
 * Finance > Fees by Country, starting from legacy's rates (mst_countries.cty_visa and cty_deposit, Dec 2026). Its other
 * fee by nationality, Cancel Permit, is already there.
 */
return new class extends Migration
{
    /** @var array<string, array{?float, float}> nationality => visa fee, security deposit; legacy had no visa fee for Laos and Thailand */
    private const LEGACY_FEES = [
        'Bangladesh' => [20, 500], 'Cambodia' => [20, 250], 'China' => [30, 1500], 'India' => [50, 750], 'Indonesia' => [15, 250],
        'Laos' => [null, 250], 'Myanmar' => [19.5, 750], 'Nepal' => [20, 750], 'Pakistan' => [20, 750], 'Philippines' => [36, 1000],
        'Sri Lanka' => [15, 750], 'Thailand' => [null, 250], 'Vietnam' => [13, 1500],
    ];

    public function up(): void
    {
        Schema::table('list_options', function (Blueprint $table) {
            $table->decimal('visa_fee', 8, 2)->nullable()->after('cancel_permit_fee');
            $table->decimal('security_deposit', 8, 2)->nullable()->after('visa_fee');
        });

        foreach (self::LEGACY_FEES as $nationality => [$visa, $deposit]) {
            DB::table('list_options')->where('list', 'nationalities')->where('value', $nationality)
                ->update(['visa_fee' => $visa, 'security_deposit' => $deposit]);
        }
    }

    public function down(): void
    {
        Schema::table('list_options', function (Blueprint $table) {
            $table->dropColumn(['visa_fee', 'security_deposit']);
        });
    }
};
