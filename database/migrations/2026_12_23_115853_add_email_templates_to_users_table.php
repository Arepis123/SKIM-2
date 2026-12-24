<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each user's own version of an email template (Support\NotifyContractorEmail), kept on their account: the template's
 * key => its subject, message and when they last saved it. Null: they use everyone's template.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('email_templates')->nullable()->after('table_columns');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('email_templates');
        });
    }
};
