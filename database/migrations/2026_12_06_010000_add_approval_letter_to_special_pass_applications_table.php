<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The CLAB CEO's signed approval letter, uploaded to approve a special pass application. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('special_pass_applications', function (Blueprint $table) {
            $table->string('approval_letter_path')->nullable();
            $table->string('approval_letter_name')->nullable();
            $table->string('approval_letter_uploaded_by')->nullable();
            $table->timestamp('approval_letter_uploaded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('special_pass_applications', function (Blueprint $table) {
            $table->dropColumn(['approval_letter_path', 'approval_letter_name', 'approval_letter_uploaded_by', 'approval_letter_uploaded_at']);
        });
    }
};
