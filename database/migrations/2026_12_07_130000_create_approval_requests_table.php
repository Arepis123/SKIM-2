<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Requests from staff for Management's approval (leave, special pass, local transfer), and Management's
 * decision on each special pass application (the CEO's signed letter then issues the passes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_requests', function (Blueprint $table) {
            $table->id();
            $table->morphs('subject');                       // leave, special_pass or local_transfer
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->dateTime('requested_at');
            $table->string('status')->default('pending')->index(); // pending, approved, rejected, withdrawn
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamps();
        });

        Schema::table('special_pass_applications', function (Blueprint $table) {
            $table->string('approval_status')->default('pending')->after('applied_by'); // Management: pending, approved, rejected
        });
    }

    public function down(): void
    {
        Schema::table('special_pass_applications', function (Blueprint $table) {
            $table->dropColumn('approval_status');
        });
        Schema::dropIfExists('approval_requests');
    }
};
