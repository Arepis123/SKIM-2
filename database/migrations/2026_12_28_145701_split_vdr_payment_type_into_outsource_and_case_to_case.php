<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Finance (28 Dec 2026): VDR is two payment types, Outsource and Case-to-Case (Receipt::TYPES). Receipts and payment
 * advices issued as VDR become the one they are: only an Outsource has a salary deposit. Their fees stay as they are.
 */
return new class extends Migration
{
    private const LINES = ['receipts' => ['receipt_lines', 'receipt_id'], 'payment_advices' => ['payment_advice_lines', 'payment_advice_id']];

    public function up(): void
    {
        foreach (self::LINES as $table => [$lines, $key]) {
            DB::table($table)->where('payment_type', 'vdr')
                ->whereIn('id', DB::table($lines)->where('fee', 'salary_deposit')->select($key))
                ->update(['payment_type' => 'vdr_outsource']);
            DB::table($table)->where('payment_type', 'vdr')->update(['payment_type' => 'vdr_case']);
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::LINES) as $table) {
            DB::table($table)->whereIn('payment_type', ['vdr_outsource', 'vdr_case'])->update(['payment_type' => 'vdr']);
        }
    }
};
