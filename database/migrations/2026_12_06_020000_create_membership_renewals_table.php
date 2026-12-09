<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Each CLAB membership term a contractor has paid for (1–12 years). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('years');
            $table->decimal('amount', 8, 2);
            $table->date('starts_at');
            $table->date('ends_at');
            $table->string('invoice_no')->nullable();
            $table->date('paid_at');
            $table->string('renewed_by');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_renewals');
    }
};
