<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('directors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('ic_no');                       // MyKad (NRIC) or passport number
            $table->string('nationality')->default('Malaysian');
            $table->string('position');                    // Managing Director, Director, Owner…
            $table->decimal('shareholding', 5, 2)->nullable(); // percent
            $table->string('phone');
            $table->string('email');
            $table->date('appointed_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('directors');
    }
};
