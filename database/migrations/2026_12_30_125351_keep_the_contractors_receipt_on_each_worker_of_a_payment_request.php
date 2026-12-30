<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A PLKS FOMEMA request can be for the workers of several contractors at once (the user, 30 Dec 2026). So who a worker was
 * with, and what that contractor paid with (its receipt, or e-CLAB's receipt no.), are kept with the worker, no longer on
 * the request.
 */
return new class extends Migration
{
    private const PURPOSES = ['fomema', 'fomema_appeal'];

    public function up(): void
    {
        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->foreignId('contractor_id')->nullable()->after('passport_no')->constrained()->nullOnDelete();
            $table->foreignId('receipt_id')->nullable()->after('contractor_id')->constrained()->nullOnDelete();
            $table->string('eclab_receipt_no')->nullable()->after('receipt_id')->index();
        });

        DB::table('payment_requests')->where('kind', 'plks')->whereIn('purpose', self::PURPOSES)->orderBy('id')->each(function (object $request): void {
            DB::table('payment_request_workers')->where('payment_request_id', $request->id)
                ->update(['contractor_id' => $request->contractor_id, 'receipt_id' => $request->receipt_id, 'eclab_receipt_no' => $request->eclab_receipt_no]);
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('receipt_id');
            $table->dropColumn('eclab_receipt_no');
        });
    }

    public function down(): void
    {
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->foreignId('receipt_id')->nullable()->after('contractor_id')->constrained()->nullOnDelete();
            $table->string('eclab_receipt_no')->nullable()->after('receipt_id');
        });

        // A request has room for one: its first worker's
        DB::table('payment_requests')->where('kind', 'plks')->whereIn('purpose', self::PURPOSES)->orderBy('id')->each(function (object $request): void {
            $line = DB::table('payment_request_workers')->where('payment_request_id', $request->id)->orderBy('id')->first();
            DB::table('payment_requests')->where('id', $request->id)->update(['receipt_id' => $line?->receipt_id, 'eclab_receipt_no' => $line?->eclab_receipt_no]);
        });

        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contractor_id');
            $table->dropConstrainedForeignId('receipt_id');
            $table->dropIndex(['eclab_receipt_no']);
            $table->dropColumn('eclab_receipt_no');
        });
    }
};
