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
        Schema::create('contractors', function (Blueprint $table) {
            $table->id();
            $table->string('registration_no')->unique(); // CLAB registration number
            $table->string('name');
            $table->string('ssm_no');                    // Companies Commission (SSM) number
            $table->string('cidb_grade', 2);             // CIDB grade G1–G7
            $table->string('state');
            $table->string('pic_name');                  // person in charge
            $table->string('phone');
            $table->unsignedInteger('workers')->default(0);
            $table->string('status');                    // active, pending, suspended, expired
            $table->date('registered_at');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contractors');
    }
};
