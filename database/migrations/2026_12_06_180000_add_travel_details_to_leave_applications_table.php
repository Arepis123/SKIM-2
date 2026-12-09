<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Travel details from CLAB's leave application form: how the worker leaves, where from, and a supporting file. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->string('transport')->nullable()->after('return_by'); // flight, ferry, land
            $table->string('exit_point')->nullable()->after('transport');
            $table->string('attachment_path')->nullable()->after('exit_point');
            $table->string('attachment_name')->nullable()->after('attachment_path');
        });
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropColumn(['transport', 'exit_point', 'attachment_path', 'attachment_name']);
        });
    }
};
