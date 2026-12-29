<?php

use App\Models\Worker;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Passport nos. are kept in capitals, without spaces (Worker::cleanPassportNo()), and matched as they are kept. Those
 * saved before that ("n 2222222") are put in the same form, or their workers would not be found by them.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'workers' => ['passport_no', 'old_passport_no'],
        'worker_past_passports' => ['passport_no'],
        'worker_documents' => ['file_no'],
        'permit_renewal_workers' => ['passport_no', 'new_passport_no'],
        'outsource_renewal_workers' => ['passport_no', 'new_passport_no'],
        'vdr_biodata' => ['passport_no'],
        'vdr_batch_workers' => ['passport_no'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            DB::table($table)->select('id', ...$columns)
                ->when($table === 'worker_documents', fn (Builder $documents) => $documents->where('type', 'passport'))
                ->chunkById(1000, fn (Collection $rows) => $rows->each(function (object $row) use ($table, $columns): void {
                    $saved = array_filter(array_intersect_key((array) $row, array_flip($columns)));
                    $changed = array_filter(array_diff_assoc(array_map(Worker::cleanPassportNo(...), $saved), $saved));
                    if ($changed !== []) {
                        DB::table($table)->where('id', $row->id)->update($changed);
                    }
                }));
        }
    }

    /** How each was written before is not kept: it is the same passport either way. */
    public function down(): void {}
};
