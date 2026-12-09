<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Worker details (from the legacy worker form): biodata, next of kin, skill and compliance,
 * employment terms; the worker's employer history (with the local transfer that moved them);
 * and documents on file. Documents keep every version (a PLKS per year, each passport, a photo per
 * permit renewal), numbered per type; the worker's photo is the latest Photo document.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            // Biodata
            $table->string('old_passport_no')->nullable()->after('passport_no');
            $table->string('passport_issue_place')->nullable()->after('passport_expires_at');
            $table->string('gender')->nullable()->after('name');
            $table->date('date_of_birth')->nullable()->after('gender');
            $table->string('place_of_birth')->nullable()->after('date_of_birth');
            $table->string('phone')->nullable();
            $table->string('address_line1')->nullable();
            $table->string('address_line2')->nullable();
            $table->string('address_line3')->nullable();
            $table->string('postcode', 10)->nullable();
            $table->string('state')->nullable();

            // Next of kin
            $table->string('next_of_kin_name')->nullable();
            $table->string('next_of_kin_relationship')->nullable();
            $table->string('next_of_kin_phone')->nullable();

            // Pay and contributions
            $table->decimal('salary', 10, 2)->nullable();
            $table->string('bank_name')->nullable();
            $table->string('bank_account_no')->nullable();
            $table->string('bank_draft_no')->nullable();
            $table->string('socso_no')->nullable();
            $table->string('kwsp_no')->nullable();

            // Skill and compliance
            $table->string('work_trade')->nullable();
            $table->date('scc_accredited_at')->nullable();
            $table->string('scc_ref_no')->nullable();
            $table->string('green_card_no')->nullable();
            $table->date('green_card_expires_at')->nullable();
            $table->boolean('biometric_registered')->default(false);

            // Employment terms
            $table->date('contract_expires_at')->nullable();
            $table->string('recruiter')->nullable();
            $table->string('person_in_charge')->nullable();
            $table->boolean('jtk_submitted')->default(false);
            $table->string('jtk_reference_no')->nullable();
        });

        Schema::create('worker_employments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->foreignId('local_transfer_id')->nullable()->constrained()->nullOnDelete();
            $table->date('started_at');
            $table->date('ended_at')->nullable();
            $table->timestamps();
        });

        Schema::create('worker_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->unsignedInteger('sequence');           // 1, 2, 3… per worker and type (PLKS-1, PLKS-2…)
            $table->string('file_name');                   // stored as, e.g. E2087904-PLKS-2.pdf
            $table->string('original_name')->nullable();   // as uploaded
            $table->string('file_no')->nullable();         // passport no. or permit no. on the document
            $table->string('description')->nullable();     // "Specify others", or a note
            $table->unsignedInteger('size');
            $table->string('path')->nullable();
            $table->string('uploaded_by');
            $table->dateTime('uploaded_at');
            $table->timestamps();
            $table->index(['worker_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('worker_documents');
        Schema::dropIfExists('worker_employments');
        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn([
                'old_passport_no', 'passport_issue_place', 'gender', 'date_of_birth', 'place_of_birth', 'phone',
                'address_line1', 'address_line2', 'address_line3', 'postcode', 'state',
                'next_of_kin_name', 'next_of_kin_relationship', 'next_of_kin_phone',
                'salary', 'bank_name', 'bank_account_no', 'bank_draft_no', 'socso_no', 'kwsp_no',
                'work_trade', 'scc_accredited_at', 'scc_ref_no', 'green_card_no', 'green_card_expires_at', 'biometric_registered',
                'contract_expires_at', 'recruiter', 'person_in_charge', 'jtk_submitted', 'jtk_reference_no',
            ]);
        });
    }
};
