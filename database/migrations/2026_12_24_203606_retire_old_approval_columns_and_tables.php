<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Takes out what approvals ran on until 24 Dec 2026, read by nothing since each kind of application moved to its
 * approval setup: users' approval step (position), the step an application waited at, its round and who sent it,
 * HOU Operation's part of a local transfer (hou_*), and when a request reached the CEO.
 *
 * Nothing is lost yet: each record's values are copied to old_approval_columns first, and the tables of steps done are
 * kept as old_*. Both go once the approvals on production are checked against them
 * (after-go-live/2026_12_25_175807_drop_old_approval_tables). Run again, it skips what is done.
 */
return new class extends Migration
{
    /** Each table's columns that go, those that are a user's id among them, and whether it is indexed by status and step together. */
    private const COLUMNS = [
        'users' => ['columns' => ['position']],
        'local_transfers' => ['columns' => ['approval_step', 'hou_outcome', 'hou_user_id', 'hou_by', 'hou_at', 'hou_note'], 'user' => 'hou_user_id'],
        'vdr_batches' => ['columns' => ['approval_step', 'approval_round', 'sent_by_id'], 'user' => 'sent_by_id'],
        'permit_renewals' => ['columns' => ['approval_step', 'approval_round', 'sent_by_id'], 'user' => 'sent_by_id', 'indexed' => true],
        'outsource_renewals' => ['columns' => ['approval_step', 'approval_round', 'sent_by_id'], 'user' => 'sent_by_id', 'indexed' => true],
        'payment_requests' => ['columns' => ['approval_step', 'approval_round', 'sent_by_id'], 'user' => 'sent_by_id', 'indexed' => true],
        'approval_requests' => ['columns' => ['reached_ceo_at']],
    ];

    /** The steps done, kept as old_*. */
    private const TABLES = ['vdr_approval_steps', 'permit_renewal_approval_steps', 'outsource_renewal_approval_steps', 'payment_request_approval_steps'];

    public function up(): void
    {
        if (! Schema::hasTable('old_approval_columns')) {
            Schema::create('old_approval_columns', function (Blueprint $table) {
                $table->id();
                $table->string('table_name', 40);
                $table->unsignedBigInteger('record_id');
                $table->json('old_values'); // each column that was filled in, by name
                $table->unique(['table_name', 'record_id']);
            });
        }

        foreach (self::COLUMNS as $name => $old) {
            if (! Schema::hasColumn($name, $old['columns'][0])) {
                continue;
            }

            $this->copy($name, $old['columns']);

            if ($old['indexed'] ?? false) {
                Schema::table($name, function (Blueprint $table) {
                    $table->index('status');
                    $table->dropIndex(['status', 'approval_step']);
                });
            }
            if (isset($old['user'])) {
                Schema::table($name, fn (Blueprint $table) => $table->dropForeign([$old['user']]));
            }
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn($old['columns']));
        }

        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name)) {
                Schema::rename($name, "old_{$name}");
            }
        }
    }

    /** Back as it was: the columns, with what each record had in them. What was added since has them empty. */
    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::rename("old_{$name}", $name);
        }

        Schema::table('users', fn (Blueprint $table) => $table->string('position')->nullable()->after('role'));
        Schema::table('approval_requests', fn (Blueprint $table) => $table->dateTime('reached_ceo_at')->nullable()->after('requested_at'));
        Schema::table('local_transfers', function (Blueprint $table) {
            $table->string('approval_step', 20)->nullable()->after('requested_by_id');
            $table->string('hou_outcome', 10)->nullable()->after('approval_step');
            $table->foreignId('hou_user_id')->nullable()->after('hou_outcome')->constrained('users')->nullOnDelete();
            $table->string('hou_by')->nullable()->after('hou_user_id');
            $table->timestamp('hou_at')->nullable()->after('hou_by');
            $table->text('hou_note')->nullable()->after('hou_at');
        });

        foreach (['vdr_batches', 'permit_renewals', 'outsource_renewals', 'payment_requests'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('approval_step')->nullable()->after('status');
                $table->unsignedInteger('approval_round')->default(0)->after('approval_step');
                $table->foreignId('sent_by_id')->nullable()->after('approval_round')->constrained('users')->nullOnDelete();
            });
            if (self::COLUMNS[$name]['indexed'] ?? false) {
                Schema::table($name, function (Blueprint $table) {
                    $table->index(['status', 'approval_step']);
                    $table->dropIndex(['status']);
                });
            }
        }

        $users = DB::table('users')->pluck('id')->flip();
        DB::table('old_approval_columns')->chunkById(500, function (Collection $rows) use ($users) {
            foreach ($rows as $row) {
                $values = json_decode($row->old_values, true);
                $user = self::COLUMNS[$row->table_name]['user'] ?? null;
                // A user deleted since
                if ($user && isset($values[$user]) && ! $users->has($values[$user])) {
                    $values[$user] = null;
                }
                DB::table($row->table_name)->where('id', $row->record_id)->update($values);
            }
        });

        Schema::drop('old_approval_columns');
    }

    /**
     * What each record of $table has in $columns, where it has anything.
     *
     * @param  list<string>  $columns
     */
    private function copy(string $table, array $columns): void
    {
        DB::table($table)->select(['id', ...$columns])->chunkById(500, function (Collection $records) use ($table) {
            $rows = $records->mapWithKeys(fn (object $record) => [$record->id => array_filter((array) $record, fn ($value, string $column) => $column !== 'id' && $value !== null && $value !== 0, ARRAY_FILTER_USE_BOTH)])
                ->filter()->map(fn (array $values, int $id) => ['table_name' => $table, 'record_id' => $id, 'old_values' => json_encode($values)])->values()->all();

            DB::table('old_approval_columns')->insertOrIgnore($rows);
        });
    }
};
