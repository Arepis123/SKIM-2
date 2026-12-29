<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Someone who left and comes again through VDR gets a second record in Labour at the handover. Their old one now points
 * to it (Worker::cameBackAs()), so SKIM still knows it is one person once a passport is renewed or corrected. None to
 * fill in: until now no one could be a candidate twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->foreignId('came_back_as_id')->nullable()->constrained('workers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('came_back_as_id');
        });
    }
};
