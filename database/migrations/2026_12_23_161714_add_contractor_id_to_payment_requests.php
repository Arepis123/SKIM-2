<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The contractor whose workers a payment request is for, when they are all one contractor's: staff sometimes do
     * FOMEMA a contractor at a time, so each has its own request (the user, 23 Dec 2026).
     */
    public function up(): void
    {
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->foreignId('contractor_id')->nullable()->after('purpose')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payment_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contractor_id');
        });
    }
};
