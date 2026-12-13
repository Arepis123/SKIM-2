<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The recruiter, typed as a name on the biodata, each batch worker and each worker, becomes a link to the
 * recruiters table. Every name in use becomes one recruiter (names that differ only in case or spacing are the
 * same one), in the country its candidates all come from, if they do. Biodata and batch workers always have a
 * recruiter; a worker may not.
 */
return new class extends Migration
{
    /** Tables with a recruiter => whether it is required. */
    private const TABLES = ['vdr_biodata' => true, 'vdr_batch_workers' => true, 'workers' => false];

    public function up(): void
    {
        foreach (array_keys(self::TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('recruiter_id')->nullable()->after('recruiter')->constrained();
            });
        }

        $rows = collect(array_keys(self::TABLES))->flatMap(fn (string $table) => DB::table($table)
            ->whereNotNull('recruiter')->select('recruiter', 'nationality')->distinct()->get())
            ->filter(fn (object $row) => trim($row->recruiter) !== '')
            ->groupBy(fn (object $row) => mb_strtolower(trim($row->recruiter)));

        foreach ($rows as $spellings) {
            $countries = $spellings->pluck('nationality')->filter()->unique();
            $recruiterId = DB::table('recruiters')->insertGetId([
                'name' => trim($spellings->first()->recruiter),
                'country' => $countries->count() === 1 ? $countries->first() : null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($spellings->pluck('recruiter')->unique() as $spelling) {
                foreach (array_keys(self::TABLES) as $table) {
                    DB::table($table)->where('recruiter', $spelling)->update(['recruiter_id' => $recruiterId]);
                }
            }
        }

        foreach (self::TABLES as $name => $required) {
            if ($required) {
                Schema::table($name, fn (Blueprint $table) => $table->unsignedBigInteger('recruiter_id')->nullable(false)->change());
            }
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('recruiter'));
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name => $required) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('recruiter')->nullable()->after('recruiter_id');
            });

            DB::table($name)->whereNotNull('recruiter_id')->update([
                'recruiter' => DB::raw("(select name from recruiters where recruiters.id = {$name}.recruiter_id)"),
            ]);

            if ($required) {
                Schema::table($name, fn (Blueprint $table) => $table->string('recruiter')->nullable(false)->change());
            }
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('recruiter_id'));
        }
    }
};
