<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Asked for in CLAB's VDR module proposal: whose name a bank account is in, a worker's email, and why a passport was replaced. */
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->string('email')->nullable()->after('phone');
        });

        Schema::table('worker_bank_accounts', function (Blueprint $table) {
            $table->string('holder_name')->nullable()->after('account_no');
        });

        Schema::table('worker_past_passports', function (Blueprint $table) {
            $table->string('reason')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('worker_past_passports', function (Blueprint $table) {
            $table->dropColumn('reason');
        });

        Schema::table('worker_bank_accounts', function (Blueprint $table) {
            $table->dropColumn('holder_name');
        });

        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn('email');
        });
    }
};
