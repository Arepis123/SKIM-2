<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            $table->string('hq_city')->nullable()->after('state');               // HQ location = city + state
            $table->date('cidb_expires_at')->nullable()->after('cidb_grade');
            $table->string('membership_status')->default('pending')->after('status'); // active, expired, pending
            $table->date('membership_expires_at')->nullable()->after('membership_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            $table->dropColumn(['hq_city', 'cidb_expires_at', 'membership_status', 'membership_expires_at']);
        });
    }
};
