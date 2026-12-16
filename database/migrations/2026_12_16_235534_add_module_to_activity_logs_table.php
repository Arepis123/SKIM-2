<?php

use App\Models\ActivityLog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each Activity Logs entry's module (ActivityLog::MODULE_LABELS), for the module filter. Entries already written get
 * theirs from their kind of record; the two lists exported on their own, from what was exported.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->string('module', 20)->nullable()->after('action');
            $table->index(['module', 'occurred_at']);
        });

        foreach (DB::table('activity_logs')->whereNotNull('subject_type')->distinct()->pluck('subject_type') as $type) {
            DB::table('activity_logs')->where('subject_type', $type)->update(['module' => ActivityLog::moduleOfType($type)]);
        }

        DB::table('activity_logs')->whereNull('subject_type')->where('description', 'like', 'Workers list:%')->update(['module' => 'labour']);
        DB::table('activity_logs')->whereNull('subject_type')->where('description', 'like', 'Access overview:%')->update(['module' => 'users']);
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropIndex(['module', 'occurred_at']);
            $table->dropColumn('module');
        });
    }
};
