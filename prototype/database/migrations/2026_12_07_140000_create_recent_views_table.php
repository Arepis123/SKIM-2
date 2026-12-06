<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Contractors and labours each user opened last, for the search's "Recently viewed". */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recent_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type');                 // contractor or worker
            $table->unsignedBigInteger('record_id');
            $table->dateTime('viewed_at');
            $table->unique(['user_id', 'type', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recent_views');
    }
};
