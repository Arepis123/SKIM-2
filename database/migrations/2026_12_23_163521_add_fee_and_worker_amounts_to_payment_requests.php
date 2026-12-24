<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * FOMEMA is paid for as a checkup (a set amount a worker, with a convenience fee a request) or an appeal (each
     * worker's own amount, by the tests FOMEMA ask for) (the user, 23 Dec 2026): each worker's amount is kept on the
     * request's worker, the fee on the request, and the amount a worker is empty when the workers' amounts differ.
     */
    public function up(): void
    {
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->decimal('amount_per_worker', 10, 2)->nullable()->change();
            $table->decimal('fee', 10, 2)->default(0)->after('workers_count');
        });

        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->decimal('amount', 10, 2)->nullable()->after('outsource_renewal_worker_id');
        });

        DB::table('payment_requests')->orderBy('id')->each(function (object $request) {
            DB::table('payment_request_workers')->where('payment_request_id', $request->id)->update(['amount' => $request->amount_per_worker]);
        });
    }

    public function down(): void
    {
        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->dropColumn('amount');
        });

        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropColumn('fee');
        });
    }
};
