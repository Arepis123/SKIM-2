<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A contract can also come from an outsource renewal: the new one a renewed
 * worker gets once the ePass is in.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('worker_contracts', function (Blueprint $table) {
            $table->foreignId('outsource_renewal_id')->nullable()->after('vdr_batch_id')->constrained()->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('worker_contracts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('outsource_renewal_id');
        });
    }
};
