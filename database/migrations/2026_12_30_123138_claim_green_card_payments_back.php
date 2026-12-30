<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Green cards: staff pay CIDB with their own money, then claim it back from Finance on a payment request (the user, 30 Dec
 * 2026). So a request keeps the proforma invoice each worker was paid on, and the CIDB receipts uploaded to it
 * (payment_request_files). No renewal waits for the claim any more: gc_paid_at goes, as the request has when it was paid.
 */
return new class extends Migration
{
    private const WORKERS = ['permit_renewal_worker_id' => 'permit_renewal_workers', 'outsource_renewal_worker_id' => 'outsource_renewal_workers'];

    public function up(): void
    {
        Schema::table('payment_request_workers', fn (Blueprint $table) => $table->string('proforma_invoice')->nullable()->after('amount')->index());

        Schema::create('payment_request_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_request_id')->constrained()->cascadeOnDelete();
            $table->string('file_name');
            $table->unsignedBigInteger('size');
            $table->string('path');
            $table->string('uploaded_by');
            $table->foreignId('uploaded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Green cards asked for already: the invoice is on the renewal's worker
        foreach (self::WORKERS as $pointer => $workers) {
            foreach (DB::table('payment_request_workers')->join('payment_requests', 'payment_requests.id', '=', 'payment_request_id')->join($workers, "{$workers}.id", '=', $pointer)
                ->where('purpose', 'green_card')->whereNotNull("{$workers}.proforma_invoice")->pluck("{$workers}.proforma_invoice", 'payment_request_workers.id') as $id => $invoice) {
                DB::table('payment_request_workers')->where('id', $id)->update(['proforma_invoice' => $invoice]);
            }
            Schema::table($workers, fn (Blueprint $table) => $table->dropColumn('gc_paid_at'));
        }
    }

    public function down(): void
    {
        foreach (self::WORKERS as $pointer => $workers) {
            Schema::table($workers, fn (Blueprint $table) => $table->date('gc_paid_at')->nullable()->after('gc_by_employer'));
            foreach (DB::table('payment_request_workers')->join('payment_requests', 'payment_requests.id', '=', 'payment_request_id')
                ->where('purpose', 'green_card')->where('status', 'paid')->whereNotNull($pointer)->pluck('paid_at', $pointer) as $id => $paidAt) {
                DB::table($workers)->where('id', $id)->update(['gc_paid_at' => $paidAt]);
            }
        }

        Schema::dropIfExists('payment_request_files');
        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->dropIndex(['proforma_invoice']);
            $table->dropColumn('proforma_invoice');
        });
    }
};
