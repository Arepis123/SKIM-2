<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Foreign workers employed by a contractor (prototype: a sample, not the full headcount).
        Schema::create('workers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('passport_no');
            $table->string('nationality');
            $table->date('permit_expires_at')->nullable();
            $table->timestamps();
        });

        // Special passes are now applied for, then approved. Pass number and validity are set on approval.
        Schema::table('special_passes', function (Blueprint $table) {
            $table->foreignId('worker_id')->nullable()->after('contractor_id')->constrained()->nullOnDelete();
            $table->date('applied_at')->nullable()->after('reason');
            $table->date('approved_at')->nullable()->after('applied_at');
            $table->string('pass_no')->nullable()->change();
            $table->date('issued_at')->nullable()->change();
            $table->date('expires_at')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('special_passes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('worker_id');
            $table->dropColumn(['applied_at', 'approved_at']);
        });

        Schema::dropIfExists('workers');
    }
};
