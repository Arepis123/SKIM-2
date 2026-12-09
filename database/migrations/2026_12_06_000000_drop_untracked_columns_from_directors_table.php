<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** SKIM does not keep a director's position, shareholding or appointment date. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('directors', function (Blueprint $table) {
            $table->dropColumn(['position', 'shareholding', 'appointed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('directors', function (Blueprint $table) {
            $table->string('position')->default('Director');
            $table->decimal('shareholding', 5, 2)->nullable();
            $table->date('appointed_at')->nullable();
        });
    }
};
