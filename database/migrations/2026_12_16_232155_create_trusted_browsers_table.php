<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Browsers a user has signed in on with an emailed code (two-step sign-in), trusted for 30 days: no code there until
 * then. The browser holds a cookie with a random token; only its hash is kept here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trusted_browsers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->dateTime('last_used_at');
            $table->dateTime('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trusted_browsers');
    }
};
