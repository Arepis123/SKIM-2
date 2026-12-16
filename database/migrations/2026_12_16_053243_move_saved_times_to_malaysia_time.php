<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SKIM now runs on Malaysia time (config app.timezone, Asia/Kuala_Lumpur, UTC+8, no daylight saving). Laravel saves a
 * time as it reads in the app's timezone, so every time saved before read in UTC: this adds the 8 hours, in every
 * date-and-time column of this database's own tables. Date-only columns stay as they are, and so do columns the
 * database stamps itself (a CURRENT_TIMESTAMP default, such as failed_jobs.failed_at).
 * Run it with the deploy that sets the timezone, straight away.
 */
return new class extends Migration
{
    private const HOURS = 8;

    public function up(): void
    {
        $this->move(self::HOURS);
    }

    public function down(): void
    {
        $this->move(-self::HOURS);
    }

    private function move(int $hours): void
    {
        foreach ($this->columns() as [$table, $column]) {
            $moved = DB::getDriverName() === 'sqlite'
                ? DB::raw("datetime(\"{$column}\", '{$hours} hours')")
                : DB::raw("date_add(`{$column}`, interval {$hours} hour)");

            DB::table($table)->whereNotNull($column)->update([$column => $moved]);
        }
    }

    /** @return list<array{0: string, 1: string}> [table, column] for each date-and-time column the app fills */
    private function columns(): array
    {
        if (DB::getDriverName() === 'sqlite') {
            $columns = [];
            foreach (DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%'") as $table) {
                foreach (DB::select("pragma table_info(\"{$table->name}\")") as $column) {
                    if (in_array(strtolower($column->type), ['datetime', 'timestamp'], true) && ! str_starts_with(strtolower((string) $column->dflt_value), 'current_timestamp')) {
                        $columns[] = [$table->name, $column->name];
                    }
                }
            }

            return $columns;
        }

        // This database only (never another schema on the server), base tables only.
        return array_map(fn (object $row) => [$row->table_name, $row->column_name], DB::select(
            "select c.table_name as table_name, c.column_name as column_name from information_schema.columns c
                join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = 'BASE TABLE'
                where c.table_schema = database() and c.data_type in ('datetime', 'timestamp')
                and coalesce(c.column_default, '') not like 'current_timestamp%'
                order by c.table_name, c.ordinal_position"
        ));
    }
};
