<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contractors have no Pending status, nor CLAB membership a Pending one: a contractor reaches SKIM from e-CLAB already
 * approved, with its membership paid. A pending contractor becomes active, and a pending membership active, or
 * expired once its expiry date has passed. In the status history the step into Pending ("New registration
 * submitted") goes, so the approval is a contractor's first step, or, for a contractor still pending, that step
 * becomes the step into Active. Down only restores the column's default: what was pending isn't known afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        $history = fn () => DB::table('contractor_status_changes');
        $stillPending = DB::table('contractors')->where('status', 'pending')->pluck('id');

        $history()->whereIn('contractor_id', $stillPending)->where('to_status', 'pending')->update(['to_status' => 'active']);
        $history()->whereNull('from_status')->where('to_status', 'pending')->delete();
        $history()->where('from_status', 'pending')->update(['from_status' => null]);
        $history()->where('to_status', 'pending')->update(['to_status' => 'active']);

        DB::table('contractors')->where('status', 'pending')->update(['status' => 'active']);
        DB::table('contractors')->where('membership_status', 'pending')->where('membership_expires_at', '<', today())->update(['membership_status' => 'expired']);
        DB::table('contractors')->where('membership_status', 'pending')->update(['membership_status' => 'active']);

        Schema::table('contractors', function (Blueprint $table) {
            $table->string('membership_status')->default('active')->change();
        });
    }

    public function down(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            $table->string('membership_status')->default('pending')->change();
        });
    }
};
