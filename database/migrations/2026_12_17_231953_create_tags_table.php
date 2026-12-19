<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Colour tags each user puts on records for themselves, as tags in the Mac's Finder (App\Models\Tag): one row per
 * user, record and colour. Only that user sees them, on the record's page and its list, which filters by them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20); // Tag::TYPES key
            $table->unsignedBigInteger('record_id');
            $table->string('color', 10); // Tag::COLORS key
            $table->unique(['user_id', 'type', 'record_id', 'color']);
            $table->index(['user_id', 'type', 'color', 'record_id']); // a list filtered by one colour
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tags');
    }
};
