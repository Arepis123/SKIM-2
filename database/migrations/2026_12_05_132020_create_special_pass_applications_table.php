<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One application covers one or more workers; each worker gets their own pass (number + validity) on approval.
        Schema::create('special_pass_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('reference_no')->nullable()->unique();   // SPA-2026-00012, set after insert
            $table->string('reason');
            $table->date('applied_at');
            $table->date('approved_at')->nullable();
            $table->boolean('cancelled')->default(false);
            $table->string('applied_by');
            $table->timestamps();
        });

        // Passes now belong to an application, which holds the reason and dates.
        DB::table('special_passes')->delete(); // prototype sample data: reseeded by ContractorRecordsSeeder

        Schema::table('special_passes', function (Blueprint $table) {
            $table->foreignId('application_id')->nullable()->after('contractor_id')->constrained('special_pass_applications')->cascadeOnDelete();
            $table->dropColumn(['reason', 'applied_at', 'approved_at']);
        });
    }

    public function down(): void
    {
        Schema::table('special_passes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('application_id');
            $table->string('reason')->default('');
            $table->date('applied_at')->nullable();
            $table->date('approved_at')->nullable();
        });

        Schema::dropIfExists('special_pass_applications');
    }
};
