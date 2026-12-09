<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Everything on the legacy "Add Labour in Batch" form, none of it typed in by staff: the recruitment system supplies
 * the candidate's details with the biodata, and the Calling Visa's expiry and fee payment come with the batch's
 * records. At handover all of it goes into the Labour worker, who also keeps their VDR application (quota approval,
 * FWCMS reference, Calling Visa). Workers fed in from other systems come with the same details.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_biodata', function (Blueprint $table) {
            $table->string('place_of_birth')->nullable()->after('date_of_birth');
            $table->string('passport_issue_place')->nullable()->after('passport_no');
            $table->date('passport_expires_at')->nullable()->after('passport_issue_place');
            $table->string('home_address')->nullable()->after('place_of_birth'); // in their own country
            $table->string('next_of_kin_name')->nullable()->after('home_address');
            $table->string('next_of_kin_relationship')->nullable()->after('next_of_kin_name');
            $table->decimal('salary', 10, 2)->nullable()->after('trade');
        });

        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->date('cv_expires_at')->nullable()->after('cv_receipt_no');   // Calling Visa
            $table->date('cv_fee_paid_at')->nullable()->after('cv_expires_at');
        });

        Schema::table('workers', function (Blueprint $table) {
            $table->string('home_address')->nullable()->after('state'); // in their own country
            $table->string('biodata_type')->nullable()->after('recruiter'); // VdrBiodata::TYPES
            $table->string('source_country')->nullable()->after('biodata_type');
            $table->string('quota_approval_no')->nullable()->after('source_country');
            $table->string('fwcms_ref')->nullable()->after('quota_approval_no');
            $table->string('cv_receipt_no')->nullable()->after('fwcms_ref');
            $table->date('cv_expires_at')->nullable()->after('cv_receipt_no');
            $table->date('cv_fee_paid_at')->nullable()->after('cv_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn(['home_address', 'biodata_type', 'source_country', 'quota_approval_no', 'fwcms_ref', 'cv_receipt_no', 'cv_expires_at', 'cv_fee_paid_at']);
        });
        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->dropColumn(['cv_expires_at', 'cv_fee_paid_at']);
        });
        Schema::table('vdr_biodata', function (Blueprint $table) {
            $table->dropColumn(['place_of_birth', 'passport_issue_place', 'passport_expires_at', 'home_address', 'next_of_kin_name', 'next_of_kin_relationship', 'salary']);
        });
    }
};
