<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deletes for good what approvals ran on until 24 Dec 2026: the steps done then (old_*_approval_steps) and the values
 * of the columns taken out (old_approval_columns), kept by 2026_12_24_203606 until the approvals were checked.
 *
 * It is in a folder of its own so that a plain "php artisan migrate" never runs it. Once the approvals on the server are
 * checked in SKIM, and the database backed up:
 *
 *     php artisan migrate --path=database/migrations/after-go-live
 *
 * It checks first that every old approval is in the approval steps SKIM uses now, and deletes nothing if one isn't.
 */
return new class extends Migration
{
    /** Each old table of steps done, by the kind of record they approved. */
    private const TABLES = [
        'vdr_batch' => ['records' => 'vdr_batches', 'steps' => 'old_vdr_approval_steps', 'column' => 'vdr_batch_id'],
        'permit_renewal' => ['records' => 'permit_renewals', 'steps' => 'old_permit_renewal_approval_steps', 'column' => 'permit_renewal_id'],
        'outsource_renewal' => ['records' => 'outsource_renewals', 'steps' => 'old_outsource_renewal_approval_steps', 'column' => 'outsource_renewal_id'],
        'payment_request' => ['records' => 'payment_requests', 'steps' => 'old_payment_request_approval_steps', 'column' => 'payment_request_id'],
    ];

    /** No longer approvals: ticked on the record now. */
    private const TICKED = ['received', 'processed'];

    public function up(): void
    {
        $missing = array_filter(array_map($this->notCarriedOver(...), array_keys(self::TABLES), self::TABLES));

        if ($missing !== []) {
            throw new RuntimeException('Nothing was deleted: some approvals from before 24 Dec 2026 are not in the approval steps SKIM uses now ('.implode('; ', $missing).'). Move them over first.');
        }

        foreach (self::TABLES as $old) {
            Schema::dropIfExists($old['steps']);
        }
        Schema::dropIfExists('old_approval_columns');
    }

    /** There is nothing to bring back but the backup taken before it. */
    public function down(): void
    {
        throw new RuntimeException('The old approval tables were deleted for good: restore the backup taken before that to have them again.');
    }

    /**
     * The records of a kind that were sent for approval then but have no approval steps now, or fewer decisions in a
     * round than were made in it: "permit_renewals 686, 687". Null if there are none.
     *
     * @param  array{records: string, steps: string, column: string}  $old
     */
    private function notCarriedOver(string $type, array $old): ?string
    {
        if (! Schema::hasTable($old['steps']) || ! Schema::hasTable('old_approval_columns')) {
            return null;
        }

        $now = DB::table('approval_request_steps')->where('subject_type', $type);
        $decided = (clone $now)->whereNotNull('outcome')->groupBy('subject_id', 'round')->get(['subject_id', 'round', DB::raw('count(*) as decisions')])
            ->mapWithKeys(fn (object $round) => ["{$round->subject_id}/{$round->round}" => (int) $round->decisions]);

        $fewer = DB::table($old['steps'])->whereNotIn('step', self::TICKED)->groupBy($old['column'], 'round')->get([$old['column'].' as id', 'round', DB::raw('count(*) as decisions')])
            ->filter(fn (object $round) => ($decided["{$round->id}/{$round->round}"] ?? 0) < (int) $round->decisions)->pluck('id');
        $without = DB::table('old_approval_columns')->where('table_name', $old['records'])->where('old_values->approval_round', '>', 0)
            ->whereIn('record_id', DB::table($old['records'])->select('id'))
            ->whereNotIn('record_id', (clone $now)->select('subject_id'))->pluck('record_id');

        $ids = $fewer->merge($without)->map(fn (int|string $id) => (int) $id)->unique()->sort()->values();

        return $ids->isEmpty() ? null : $old['records'].' '.$ids->take(10)->implode(', ').($ids->count() > 10 ? ' and '.($ids->count() - 10).' more' : '');
    }
};
