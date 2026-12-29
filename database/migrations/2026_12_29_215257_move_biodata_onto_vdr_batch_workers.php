<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VDR > Candidates is gone: as in the legacy system, a worker is added to a batch with their biodata, and none waits
 * outside one. What vdr_biodata held of each batch worker is on their own row now. The old table is kept, those in no
 * batch too, as old_vdr_biodata, until migrations/after-go-live deletes it.
 *
 * There are six biodata types now, as in CLAB's VDR Module proposal: those under an Outsource workorder end in _outsource.
 */
return new class extends Migration
{
    /** The columns moved: the same name in both tables. */
    private const DETAILS = [
        'passport_issue_place', 'passport_expires_at', 'gender', 'date_of_birth', 'place_of_birth', 'trade', 'salary',
        'home_address', 'next_of_kin_name', 'next_of_kin_relationship',
    ];

    private const TYPES = ['own', 'clab', 'clab_iv'];

    public function up(): void
    {
        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->string('passport_issue_place')->nullable()->after('passport_no');
            $table->date('passport_expires_at')->nullable()->after('passport_issue_place');
            $table->string('gender', 1)->nullable()->after('nationality');
            $table->date('date_of_birth')->nullable()->after('gender');
            $table->string('place_of_birth')->nullable()->after('date_of_birth');
            $table->string('trade')->nullable()->after('biodata_type');
            $table->decimal('salary', 10, 2)->nullable()->after('trade');
            $table->string('home_address')->nullable()->after('salary'); // in their own country
            $table->string('next_of_kin_name')->nullable()->after('home_address');
            $table->string('next_of_kin_relationship')->nullable()->after('next_of_kin_name');
        });
        Schema::table('vdr_biodata', fn (Blueprint $table) => $table->unsignedBigInteger('vdr_batch_worker_id')->nullable()->after('id'));

        DB::table('vdr_batch_workers')->whereNotNull('vdr_biodata_id')->update(collect(self::DETAILS)
            ->mapWithKeys(fn (string $column) => [$column => DB::raw("(select {$column} from vdr_biodata where vdr_biodata.id = vdr_batch_workers.vdr_biodata_id)")])->all());
        DB::table('vdr_biodata')->update(['vdr_batch_worker_id' => DB::raw('(select id from vdr_batch_workers where vdr_batch_workers.vdr_biodata_id = vdr_biodata.id)')]);
        foreach (self::TYPES as $type) {
            foreach ($this->outsourced() as $workers) {
                $workers->where('biodata_type', $type)->update(['biodata_type' => "{$type}_outsource"]);
            }
        }

        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->dropForeign(['vdr_biodata_id']);
            $table->dropUnique(['vdr_biodata_id']);
            $table->dropColumn('vdr_biodata_id');
        });
        // A recruiter only the old table has can be deleted
        Schema::table('vdr_biodata', fn (Blueprint $table) => $table->dropForeign(['recruiter_id']));
        Schema::rename('vdr_biodata', 'old_vdr_biodata');
    }

    /** Back to candidates: those added to a batch since are given biodata of their own first. */
    public function down(): void
    {
        if (! Schema::hasTable('old_vdr_biodata')) {
            throw new RuntimeException('The old biodata was deleted for good: restore the backup taken before that to go back.');
        }

        Schema::rename('old_vdr_biodata', 'vdr_biodata');
        Schema::table('vdr_biodata', fn (Blueprint $table) => $table->foreign('recruiter_id')->references('id')->on('recruiters'));
        foreach (self::TYPES as $type) {
            DB::table('vdr_batch_workers')->where('biodata_type', "{$type}_outsource")->update(['biodata_type' => $type]);
            DB::table('workers')->where('biodata_type', "{$type}_outsource")->update(['biodata_type' => $type]);
        }
        DB::table('vdr_batch_workers')->whereNotIn('id', DB::table('vdr_biodata')->whereNotNull('vdr_batch_worker_id')->select('vdr_batch_worker_id'))->get()
            ->each(fn (object $worker) => DB::table('vdr_biodata')->insert([
                'vdr_batch_worker_id' => $worker->id, 'reference_no' => "BATCH-{$worker->vdr_batch_id}-{$worker->id}", 'type' => $worker->biodata_type, 'name' => $worker->name,
                'passport_no' => $worker->passport_no, 'nationality' => $worker->nationality, 'recruiter_id' => $worker->recruiter_id,
                'received_at' => substr($worker->created_at ?? now()->toDateString(), 0, 10), 'created_at' => $worker->created_at, 'updated_at' => $worker->updated_at,
            ] + ['gender' => $worker->gender ?? 'M'] + array_intersect_key((array) $worker, array_flip(self::DETAILS))));

        Schema::table('vdr_batch_workers', fn (Blueprint $table) => $table->foreignId('vdr_biodata_id')->nullable()->after('vdr_batch_id')->unique()->constrained('vdr_biodata')->nullOnDelete());
        DB::table('vdr_batch_workers')->update(['vdr_biodata_id' => DB::raw('(select id from vdr_biodata where vdr_biodata.vdr_batch_worker_id = vdr_batch_workers.id)')]);

        Schema::table('vdr_batch_workers', fn (Blueprint $table) => $table->dropColumn(self::DETAILS));
        Schema::table('vdr_biodata', fn (Blueprint $table) => $table->dropColumn('vdr_batch_worker_id'));
    }

    /**
     * Workers applied for under an Outsource workorder: in their batch, and in Labour since. Workers in Labour who came
     * in no batch SKIM has are told by their own type.
     *
     * @return list<Builder>
     */
    private function outsourced(): array
    {
        $batches = DB::table('vdr_batches')->join('vdr_workorders', 'vdr_workorders.id', '=', 'vdr_batches.vdr_workorder_id')
            ->where('vdr_workorders.worker_type', 'outsource')->select('vdr_batches.id');
        $cameIn = fn () => DB::table('vdr_batch_workers')->whereNotNull('worker_id')->select('worker_id');

        return [
            DB::table('vdr_batch_workers')->whereIn('vdr_batch_id', $batches),
            DB::table('workers')->whereIn('id', $cameIn()->whereIn('vdr_batch_id', $batches)),
            DB::table('workers')->where('type', 'outsource')->whereNotIn('id', $cameIn()),
        ];
    }
};
