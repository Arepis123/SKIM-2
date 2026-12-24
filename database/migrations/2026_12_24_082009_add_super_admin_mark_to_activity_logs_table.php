<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every Super Admin action is marked as one, at the moment it is written (by_super_admin), so the mark stays right if
 * their role changes later; those entries are kept for good. on_behalf_of: whose step a decision was, when it was made
 * for someone else (ActivityLog::actingFor), with their name as it was then. Entries already written are marked
 * from their user's role now: the nearest there is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->boolean('by_super_admin')->default(false)->after('user_name');
            $table->foreignId('on_behalf_of_id')->nullable()->after('by_super_admin')->constrained('users')->nullOnDelete();
            $table->string('on_behalf_of_name', 100)->nullable()->after('on_behalf_of_id');
            $table->index(['by_super_admin', 'occurred_at']);
        });

        DB::table('activity_logs')
            ->whereIn('user_id', DB::table('users')->where('role', 'super_admin')->select('id'))
            ->update(['by_super_admin' => true]);
    }

    public function down(): void
    {
        Schema::table('activity_logs', function (Blueprint $table) {
            $table->dropIndex(['by_super_admin', 'occurred_at']);
            $table->dropConstrainedForeignId('on_behalf_of_id');
            $table->dropColumn(['by_super_admin', 'on_behalf_of_name']);
        });
    }
};
