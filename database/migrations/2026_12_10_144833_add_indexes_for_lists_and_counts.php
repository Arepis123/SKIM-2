<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for queries that run often against every worker: active workers counted per contractor (the dashboards'
 * largest contractors and employer count), active workers listed by name (the worker pickers and the labour list's
 * status filter), and workers of one nationality listed by name (the labour list's nationality filter and its list
 * of nationalities). The pending approvals badge counts approval requests on every page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->index(['status', 'contractor_id']);
            $table->index(['status', 'name']);
            $table->index(['nationality', 'name']);
        });

        Schema::table('approval_requests', function (Blueprint $table) {
            $table->index(['status', 'requested_by']);
        });
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropIndex(['status', 'contractor_id']);
            $table->dropIndex(['status', 'name']);
            $table->dropIndex(['nationality', 'name']);
        });

        Schema::table('approval_requests', function (Blueprint $table) {
            $table->dropIndex(['status', 'requested_by']);
        });
    }
};
