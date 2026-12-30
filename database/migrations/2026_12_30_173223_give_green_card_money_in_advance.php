<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Green cards: Finance transfer the money to the staff who ask for it, who then pay CIDB in CIMS and give the proforma
 * invoice and the receipt (the user, 30 Dec 2026). Nothing is claimed back, so a request no longer has invoices of its own:
 * the one a worker was paid on is with them in their renewal.
 *
 * Workers already at a step when its payment was brought in (29 Dec 2026) went on without it: one submitted to JIM straight
 * to JIM's result, without a Lanjutan payment, and one whose permit was back, renewed, straight to the TP, without a green
 * card. Both are still to be paid, so they are asked for like any other's (the user, 30 Dec 2026); only a worker past the
 * step already goes on without it.
 */
return new class extends Migration
{
    private const WORKERS = ['permit_renewal_worker_id' => 'permit_renewal_workers', 'outsource_renewal_worker_id' => 'outsource_renewal_workers'];

    public function up(): void
    {
        foreach (self::WORKERS as $pointer => $workers) {
            DB::table('payment_request_workers')->whereNotNull($pointer)->whereNotNull('proforma_invoice')->orderBy('id')->get([$pointer, 'proforma_invoice'])
                ->each(fn (object $line) => DB::table($workers)->where('id', $line->{$pointer})->update(['proforma_invoice' => $line->proforma_invoice]));
        }

        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->dropIndex(['proforma_invoice']);
            $table->dropColumn('proforma_invoice');
        });

        // Outsource workers never went on without a Lanjutan
        DB::table('permit_renewal_workers')->where('stage', 'submitted')->where('without_lanjutan', true)->update(['without_lanjutan' => false]);

        foreach (['permit_renewal_workers' => 'jim_received', 'outsource_renewal_workers' => 'epass_received'] as $workers => $renewed) {
            DB::table($workers)->where('stage', $renewed)->where('without_gc', true)->update(['without_gc' => false]);
        }
    }

    /** Those whose Lanjutan or green card is to be paid stay so. */
    public function down(): void
    {
        Schema::table('payment_request_workers', fn (Blueprint $table) => $table->string('proforma_invoice')->nullable()->after('amount')->index());

        foreach (self::WORKERS as $pointer => $workers) {
            DB::table('payment_request_workers')->join('payment_requests', 'payment_requests.id', '=', 'payment_request_id')->join($workers, "{$workers}.id", '=', $pointer)
                ->where('purpose', 'green_card')->whereNotNull("{$workers}.proforma_invoice")->pluck("{$workers}.proforma_invoice", 'payment_request_workers.id')
                ->each(fn (string $invoice, int $id) => DB::table('payment_request_workers')->where('id', $id)->update(['proforma_invoice' => $invoice]));
        }
    }
};
