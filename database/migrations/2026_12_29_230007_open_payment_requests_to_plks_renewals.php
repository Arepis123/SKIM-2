<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment requests for PLKS renewals too, not only outsource ones. A request is for one kind of renewal: a PLKS one may be
 * for the workers of several renewals (Lanjutan, green card), or of none yet (FOMEMA, before the renewal is opened, once
 * the contractor has paid: its receipt, or e-CLAB's receipt no.). So each worker on a request is kept with their name and
 * passport.
 *
 * And two steps on each worker's way to a new permit: Lanjutan paid (PLKS, as outsource already has it) and the green card
 * processed with CIDB, then paid. A worker already past one when this runs goes on without it (without_lanjutan, without_gc).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('outsource_renewal_id')->nullable()->change();
            $table->string('kind')->default('outsource')->after('id')->index(); // plks, outsource
            $table->foreignId('receipt_id')->nullable()->after('contractor_id')->constrained()->nullOnDelete();
            $table->string('eclab_receipt_no')->nullable()->after('receipt_id');
        });

        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->unsignedBigInteger('outsource_renewal_worker_id')->nullable()->change();
            $table->foreignId('permit_renewal_worker_id')->nullable()->after('outsource_renewal_worker_id')->constrained()->cascadeOnDelete();
            $table->foreignId('worker_id')->nullable()->after('permit_renewal_worker_id')->constrained()->nullOnDelete();
            $table->string('name')->default('')->after('worker_id');
            $table->string('passport_no')->default('')->after('name');

            $table->unique(['payment_request_id', 'permit_renewal_worker_id'], 'payment_request_plks_workers_unique');
        });

        DB::table('payment_request_workers')->orderBy('id')->each(function (object $line): void {
            $worker = DB::table('outsource_renewal_workers')->find($line->outsource_renewal_worker_id);
            DB::table('payment_request_workers')->where('id', $line->id)
                ->update(['worker_id' => $worker->worker_id, 'name' => $worker->name, 'passport_no' => $worker->passport_no]);
        });

        // Requests from before 23 Dec 2026 have no contractor kept, whoever they are for: where their workers were placed, if it is one
        DB::table('payment_requests')->whereNull('contractor_id')->eachById(function (object $request): void {
            $contractors = DB::table('payment_request_workers')->join('outsource_renewal_workers', 'outsource_renewal_workers.id', '=', 'payment_request_workers.outsource_renewal_worker_id')
                ->where('payment_request_id', $request->id)->distinct()->pluck('contractor_id');
            if ($contractors->count() === 1 && $contractors->first() !== null) {
                DB::table('payment_requests')->where('id', $request->id)->update(['contractor_id' => $contractors->first()]);
            }
        });

        Schema::table('permit_renewal_workers', function (Blueprint $table) {
            $table->date('paid_at')->nullable()->after('jim_submission_note'); // the Lanjutan payment
            $table->boolean('without_lanjutan')->default(false)->after('paid_at');
            $this->greenCardColumns($table, 'jim_received_by');
        });
        Schema::table('outsource_renewal_workers', fn (Blueprint $table) => $this->greenCardColumns($table, 'epass_received_by'));

        DB::table('permit_renewal_workers')->whereIn('stage', ['submitted', 'jim_received', 'tp_received', 'contractor_told', 'completed'])->update(['without_lanjutan' => true]);
        DB::table('permit_renewal_workers')->whereIn('stage', ['jim_received', 'tp_received', 'contractor_told', 'completed'])->update(['without_gc' => true]);
        DB::table('outsource_renewal_workers')->whereIn('stage', ['epass_received', 'tp_received', 'completed'])->update(['without_gc' => true]);
    }

    public function down(): void
    {
        // A worker at a step that goes: back at the one before it
        DB::table('permit_renewal_workers')->where('stage', 'paid')->update(['stage' => 'submitted']);
        DB::table('permit_renewal_workers')->where('stage', 'gc_processed')->update(['stage' => 'jim_received']);
        DB::table('outsource_renewal_workers')->where('stage', 'gc_processed')->update(['stage' => 'epass_received']);
        DB::table('permit_renewals')->where('status', 'paid')->update(['status' => 'submitted']);
        DB::table('permit_renewals')->where('status', 'gc_processed')->update(['status' => 'jim_received']);
        DB::table('outsource_renewals')->where('status', 'gc_processed')->update(['status' => 'epass_received']);

        $greenCard = ['gc_processed_at', 'gc_processed_by', 'proforma_invoice', 'gc_by_employer', 'gc_paid_at', 'without_gc'];
        Schema::table('outsource_renewal_workers', fn (Blueprint $table) => $table->dropColumn($greenCard));
        Schema::table('permit_renewal_workers', fn (Blueprint $table) => $table->dropColumn(['paid_at', 'without_lanjutan', ...$greenCard]));

        DB::table('payment_requests')->where('kind', 'plks')->delete();
        Schema::table('payment_request_workers', function (Blueprint $table) {
            $table->dropUnique('payment_request_plks_workers_unique');
            $table->dropConstrainedForeignId('permit_renewal_worker_id');
            $table->dropConstrainedForeignId('worker_id');
            $table->dropColumn(['name', 'passport_no']);
            $table->unsignedBigInteger('outsource_renewal_worker_id')->nullable(false)->change();
        });
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropConstrainedForeignId('receipt_id');
            $table->dropColumn(['kind', 'eclab_receipt_no']);
            $table->unsignedBigInteger('outsource_renewal_id')->nullable(false)->change();
        });
    }

    private function greenCardColumns(Blueprint $table, string $after): void
    {
        $table->date('gc_processed_at')->nullable()->after($after);
        $table->string('gc_processed_by')->nullable()->after('gc_processed_at');
        $table->string('proforma_invoice')->nullable()->after('gc_processed_by');
        $table->boolean('gc_by_employer')->default(false)->after('proforma_invoice'); // the employer pays CIDB: nothing to request
        $table->date('gc_paid_at')->nullable()->after('gc_by_employer');
        $table->boolean('without_gc')->default(false)->after('gc_paid_at');
    }
};
