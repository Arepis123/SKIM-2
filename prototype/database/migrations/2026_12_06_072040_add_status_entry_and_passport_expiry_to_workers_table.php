<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->string('type')->default('normal')->after('nationality');
            $table->string('status')->default('active')->after('type');
            $table->string('substatus')->default('Hired')->after('status');
            $table->date('entered_at')->nullable()->after('substatus');
            $table->date('passport_expires_at')->nullable()->after('passport_no');
        });
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn(['type', 'status', 'substatus', 'entered_at', 'passport_expires_at']);
        });
    }
};
