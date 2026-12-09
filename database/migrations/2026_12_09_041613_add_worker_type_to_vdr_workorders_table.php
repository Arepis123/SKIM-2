<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A workorder brings in either Normal workers (the contractor's own) or Outsource workers (CLAB's), never both:
 * the legacy system kept them in separate modules. Every batch under the workorder is of its type.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_workorders', function (Blueprint $table) {
            $table->string('worker_type')->default('normal')->after('contractor_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('vdr_workorders', function (Blueprint $table) {
            $table->dropIndex(['worker_type']);
            $table->dropColumn('worker_type');
        });
    }
};
