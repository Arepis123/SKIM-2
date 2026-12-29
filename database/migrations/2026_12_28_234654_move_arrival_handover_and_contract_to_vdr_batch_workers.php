<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The workers of a VDR batch arrive on different dates, so each now has their own: when they were said not to have turned
 * up (PTM), handed over, and, outsourced, the contract made for them before the handover. Until now a batch had one date
 * for all of these, and one contract: its workers get the batch's. The contract's columns leave the batch; its
 * handed_over_at and arrived_at stay, as the first of its workers' dates.
 */
return new class extends Migration
{
    private const CONTRACT = ['contract_months', 'contract_starts_at', 'contract_generated_at', 'contract_generated_by'];

    public function up(): void
    {
        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->date('ptm_at')->nullable();
            $table->date('handed_over_at')->nullable();
            $table->unsignedTinyInteger('contract_months')->nullable();
            $table->date('contract_starts_at')->nullable();
            $table->timestamp('contract_generated_at')->nullable();
            $table->string('contract_generated_by')->nullable();
        });

        $ofBatch = fn (string $column) => DB::raw("(select {$column} from vdr_batches where vdr_batches.id = vdr_batch_workers.vdr_batch_id)");
        $inBatches = fn (string $with) => fn (Builder $query) => $query->select('id')->from('vdr_batches')->whereNotNull($with);
        $came = fn () => DB::table('vdr_batch_workers')->where('is_ptm', false);

        DB::table('vdr_batch_workers')->where('is_ptm', true)->update(['ptm_at' => $ofBatch('arrived_at')]);
        $came()->whereNull('entry_date')->whereIn('vdr_batch_id', $inBatches('arrived_at'))->update(['entry_date' => $ofBatch('arrived_at')]);
        $came()->whereIn('vdr_batch_id', $inBatches('handed_over_at'))->update(['handed_over_at' => $ofBatch('handed_over_at')]);
        $came()->whereIn('vdr_batch_id', $inBatches('contract_generated_at'))->update([
            'contract_months' => $ofBatch('coalesce(contract_months, 12)'),
            'contract_starts_at' => $ofBatch('contract_starts_at'),
            'contract_generated_at' => $ofBatch('contract_generated_at'),
            'contract_generated_by' => $ofBatch('contract_generated_by'),
        ]);

        // An eVisa counts as a visa now: batches waiting for a Calling Visa, with an eVisa printed already, have theirs
        $firstEvisa = '(select min(evisa_printed_at) from vdr_batch_workers where vdr_batch_workers.vdr_batch_id = vdr_batches.id and is_ptm = 0)';
        DB::table('vdr_batches')->where('status', 'submitted')->whereRaw("{$firstEvisa} is not null")
            ->update(['visa_approved_at' => DB::raw($firstEvisa), 'status' => 'visa_approved']);

        $this->addMissingContracts();

        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->dropIndex(['contract_ends_at']);
            $table->dropColumn([...self::CONTRACT, 'contract_ends_at']);
        });
    }

    /** When workers are due back is now read from their contracts: those handed over before contracts were kept get theirs. */
    private function addMissingContracts(): void
    {
        DB::table('vdr_batch_workers')
            ->join('vdr_batches', 'vdr_batches.id', '=', 'vdr_batch_workers.vdr_batch_id')
            ->join('vdr_workorders', 'vdr_workorders.id', '=', 'vdr_batches.vdr_workorder_id')
            ->join('workers', 'workers.id', '=', 'vdr_batch_workers.worker_id')
            ->whereNotNull('vdr_batch_workers.contract_starts_at')->whereNotNull('vdr_batch_workers.handed_over_at')
            ->where('workers.status', 'active')->whereColumn('workers.contractor_id', 'vdr_workorders.contractor_id')
            ->whereNotExists(fn (Builder $query) => $query->from('worker_contracts')->whereColumn('worker_contracts.worker_id', 'workers.id'))
            ->select('vdr_batch_workers.vdr_batch_id', 'vdr_batch_workers.worker_id', 'vdr_workorders.contractor_id', 'vdr_batch_workers.contract_months',
                'vdr_batch_workers.contract_generated_by', 'vdr_batches.contract_starts_at', 'vdr_batches.contract_ends_at')
            ->get()
            ->each(fn (object $worker) => DB::table('worker_contracts')->insert([
                'contractor_id' => $worker->contractor_id, 'worker_id' => $worker->worker_id, 'vdr_batch_id' => $worker->vdr_batch_id,
                'period_months' => $worker->contract_months, 'starts_at' => $worker->contract_starts_at, 'ends_at' => $worker->contract_ends_at,
                'created_by' => $worker->contract_generated_by, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }

    /**
     * A batch gets the contract of its workers back: the first one made, when they have several. It has one arrival and
     * one handover again: a worker still to arrive after it, or to be handed over, is one who did not turn up (PTM), as
     * the batch goes on without them. It is complete if all its other workers have their PLKS.
     */
    public function down(): void
    {
        $leftBehind = fn (string $by, string $without) => DB::table('vdr_batch_workers')->whereNull($without)
            ->whereIn('vdr_batch_id', fn (Builder $query) => $query->select('id')->from('vdr_batches')->whereNotNull($by));
        $leftBehind('arrived_at', 'entry_date')->update(['is_ptm' => true]);
        $leftBehind('handed_over_at', 'handed_over_at')->update(['is_ptm' => true]);

        $came = fn (Builder $query) => $query->from('vdr_batch_workers')->whereColumn('vdr_batch_workers.vdr_batch_id', 'vdr_batches.id')->where('is_ptm', false);
        DB::table('vdr_batches')->where('status', 'handed_over')->whereExists($came)->whereNotExists(fn (Builder $query) => $came($query)->whereNull('plks_printed_at'))
            ->update(['status' => 'completed', 'completed_at' => DB::raw('(select max(plks_printed_at) from vdr_batch_workers where vdr_batch_workers.vdr_batch_id = vdr_batches.id)')]);

        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->unsignedTinyInteger('contract_months')->nullable();
            $table->date('contract_starts_at')->nullable();
            $table->date('contract_ends_at')->nullable()->index();
            $table->timestamp('contract_generated_at')->nullable();
            $table->string('contract_generated_by')->nullable();
        });

        DB::table('vdr_batch_workers')->whereNotNull('contract_generated_at')->orderBy('contract_generated_at')->orderBy('id')->get()
            ->unique('vdr_batch_id')
            ->each(fn (object $worker) => DB::table('vdr_batches')->where('id', $worker->vdr_batch_id)->update([
                'contract_ends_at' => Carbon::parse($worker->contract_starts_at)->addMonthsNoOverflow($worker->contract_months)->subDay()->toDateString(),
            ] + collect((array) $worker)->only(self::CONTRACT)->all()));

        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->dropColumn(['ptm_at', 'handed_over_at', ...self::CONTRACT]);
        });
    }
};
