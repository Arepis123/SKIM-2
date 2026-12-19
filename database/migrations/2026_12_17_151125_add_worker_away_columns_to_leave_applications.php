<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * While a worker is away on approved leave, SKIM sets their substatus to Leave With Notice (LeaveApplication::markAway)
 * and puts back the one they had when they return (markBack): when it did, and what to put back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->timestamp('worker_away_at')->nullable()->after('returned_at');
            $table->string('worker_substatus_before')->nullable()->after('worker_away_at');
        });
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropColumn(['worker_away_at', 'worker_substatus_before']);
        });
    }
};
