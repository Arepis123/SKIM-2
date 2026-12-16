<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Labour > Change Status opens on History, every worker's status changes newest first: an index on changed_at
 * keeps that first page quick once the legacy workers' history is in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('worker_status_changes', function (Blueprint $table) {
            $table->index('changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('worker_status_changes', function (Blueprint $table) {
            $table->dropIndex(['changed_at']);
        });
    }
};
