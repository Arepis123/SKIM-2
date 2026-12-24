<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Processed is a status ticked on a PLKS or outsource renewal before its approval, no longer a step of it: who ticked it
 * and when, by name as it was then.
 */
return new class extends Migration
{
    private const TABLES = ['permit_renewals', 'outsource_renewals'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dateTime('processed_at')->nullable()->after('sent_by_id');
                $table->foreignId('processed_by_id')->nullable()->after('processed_at')->constrained('users')->nullOnDelete();
                $table->string('processed_by')->nullable()->after('processed_by_id');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('processed_by_id');
                $table->dropColumn(['processed_at', 'processed_by']);
            });
        }
    }
};
