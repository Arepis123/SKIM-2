<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for how workers are looked up. Most screens count or list active workers, so status leads:
 * by nationality and type (the dashboards' breakdowns and the labour list's filters), and by permit or passport
 * expiry (expiring soon, police report due). A contractor's workers are listed by name, the labour list sorts by
 * name, and passport no. is searched and matched (bulk status change, the uniqueness check).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->index(['status', 'nationality']);
            $table->index(['status', 'type']);
            $table->index(['status', 'permit_expires_at']);
            $table->index(['status', 'passport_expires_at']);
            $table->index('substatus');
            $table->index(['contractor_id', 'name']);
            $table->index('passport_no');
            $table->index('name');
        });
    }

    /**
     * MySQL and MariaDB drop the contractor foreign key's own index once (contractor_id, name) can serve it, and
     * refuse to drop that index while the key needs it: the key gets its own index back first.
     */
    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->index('contractor_id', 'workers_contractor_id_foreign');
            $table->dropIndex(['status', 'nationality']);
            $table->dropIndex(['status', 'type']);
            $table->dropIndex(['status', 'permit_expires_at']);
            $table->dropIndex(['status', 'passport_expires_at']);
            $table->dropIndex(['substatus']);
            $table->dropIndex(['contractor_id', 'name']);
            $table->dropIndex(['passport_no']);
            $table->dropIndex(['name']);
        });
    }
};
