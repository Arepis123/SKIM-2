<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A director's phone and email are contact details CLAB may not have (SSM gives the name and IC no. only), so Edit
 * contractor leaves them optional.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('directors', function (Blueprint $table) {
            $table->string('phone')->nullable()->change();
            $table->string('email')->nullable()->change();
        });

        DB::table('directors')->where('phone', '')->update(['phone' => null]);
        DB::table('directors')->where('email', '')->update(['email' => null]);
    }

    public function down(): void
    {
        DB::table('directors')->whereNull('phone')->update(['phone' => '']);
        DB::table('directors')->whereNull('email')->update(['email' => '']);

        Schema::table('directors', function (Blueprint $table) {
            $table->string('phone')->nullable(false)->change();
            $table->string('email')->nullable(false)->change();
        });
    }
};
