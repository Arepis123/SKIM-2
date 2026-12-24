<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuration › Status Lists: the users who may tick Received, Processed, Mark as paid and Mark as done
 * (App\Support\StatusLists). Deleting a user takes them off every list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('status_list_members', function (Blueprint $table) {
            $table->id();
            $table->string('list_key', 40); // StatusLists::LISTS
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('added_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['list_key', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('status_list_members');
    }
};
