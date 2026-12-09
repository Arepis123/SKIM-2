<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VDR (Visa Dengan Rujukan): bringing new foreign workers in for a contractor.
 * A workorder is one contractor's VDR file, with the government's quota approval. Workers are applied for in
 * batches; each worker comes from the biodata pool, which another system supplies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vdr_workorders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('workorder_no')->unique(); // running no / month / year, e.g. 100142/05/26
            $table->string('ack_no')->nullable();
            $table->date('submitted_at')->index();
            $table->string('created_by')->nullable();
            $table->timestamps();
        });

        // The government's approval letter: how many workers the contractor may bring in, until when
        Schema::create('vdr_quotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vdr_workorder_id')->constrained()->cascadeOnDelete();
            $table->string('approval_no');
            $table->unsignedInteger('approved_count');
            $table->date('approved_at')->nullable();
            $table->date('expires_at')->index();
            $table->timestamps();
        });

        // Candidates from the recruitment system. OWN: the contractor's own candidate; CLAB: any contractor may take them.
        Schema::create('vdr_biodata', function (Blueprint $table) {
            $table->id();
            $table->string('reference_no')->unique();
            $table->string('type'); // own, clab
            $table->foreignId('contractor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('passport_no')->unique();
            $table->string('nationality')->index();
            $table->string('gender', 1)->default('M');
            $table->date('date_of_birth')->nullable();
            $table->string('recruiter');
            $table->string('trade')->nullable();
            $table->date('received_at');
            $table->timestamps();
        });

        Schema::create('vdr_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vdr_workorder_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('batch_no')->unique(); // running across all workorders
            $table->string('status')->index();
            $table->string('country');
            $table->string('branch');
            $table->date('submitted_at')->index();
            $table->string('receipt_no')->nullable();
            $table->string('person_in_charge');
            $table->string('attending_officer')->nullable();
            $table->string('sender_name');
            $table->string('sender_ic_no')->nullable();
            $table->string('sender_phone');
            $table->string('sender_email')->nullable();
            $table->boolean('is_replacement')->default(false);
            $table->date('replacement_at')->nullable();
            $table->string('replacement_reason')->nullable();
            $table->date('closed_at')->nullable();
            $table->string('close_reason')->nullable();
            $table->timestamps();
        });

        // Each worker applied for in a batch: a copy of the biodata, then what happens to them
        Schema::create('vdr_batch_workers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vdr_batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vdr_biodata_id')->nullable()->unique()->constrained('vdr_biodata')->nullOnDelete();
            $table->string('name');
            $table->string('passport_no');
            $table->string('nationality');
            $table->string('recruiter');
            $table->string('biodata_type'); // own, clab
            $table->string('fwcms_ref')->nullable();
            $table->string('quota_approval_no')->nullable();
            $table->date('entry_date')->nullable();
            $table->boolean('is_ptm')->default(false); // Pekerja Tidak Masuk: did not turn up on the arrival date
            $table->string('cv_receipt_no')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vdr_batch_workers');
        Schema::dropIfExists('vdr_batches');
        Schema::dropIfExists('vdr_biodata');
        Schema::dropIfExists('vdr_quotas');
        Schema::dropIfExists('vdr_workorders');
    }
};
