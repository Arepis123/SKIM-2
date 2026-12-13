<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PLKS renewal (Renewal module): a contractor's application, from e-CLAB or at the counter, to renew its Normal workers' work permits,
 * as the legacy renewal workorder kept it. It replaces the placeholder permit_renewals table, which only ever held
 * demo rows for the Management dashboard. Approval steps and the tracking log work as VDR's do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('permit_renewals');

        Schema::create('permit_renewals', function (Blueprint $table) {
            $table->id();
            $table->string('workorder_no')->unique(); // "100250/12/26", one running number with VDR workorders
            $table->string('workorder_type')->default('plks'); // plks (Normal/PLKS), special_pass
            $table->string('eclab_no')->nullable()->index(); // "eCLAB-2921" when it came from e-CLAB through its API
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('branch', 5);
            $table->string('status');
            $table->string('approval_step')->nullable(); // the step waiting, while in approval
            $table->unsignedInteger('approval_round')->default(0);
            $table->date('submitted_at');
            $table->string('person_in_charge');
            $table->string('attending_officer')->nullable();
            $table->string('created_by');
            $table->string('sender_name');
            $table->string('sender_ic_no')->nullable();
            $table->string('sender_phone');
            $table->string('sender_email')->nullable();
            $table->json('documents_received')->nullable(); // required document key => {on, by}
            $table->string('receipt_no')->nullable(); // the official receipt no., or from e-CLAB, the payment's ref. no.
            $table->json('fees')->nullable(); // fee keys paid
            $table->unsignedInteger('workers_count')->default(0);
            $table->unsignedInteger('renewed_count')->nullable(); // once JIM's result is in
            $table->date('jim_submitted_at')->nullable();
            $table->string('jim_submitted_by')->nullable();
            $table->string('jim_submission_note')->nullable();
            $table->date('jim_received_at')->nullable();
            $table->string('jim_received_by')->nullable();
            $table->string('jim_ref_no')->nullable();
            $table->date('tp_received_at')->nullable();
            $table->string('tp_received_by')->nullable();
            $table->date('contractor_told_at')->nullable(); // at the counter: the contractor told the ePass is ready
            $table->string('contractor_told_by')->nullable();
            $table->string('contractor_told_via')->nullable(); // email, phone
            $table->string('handover_type')->nullable(); // at the counter: counter, courier
            $table->string('courier_tracking_no')->nullable();
            $table->date('completed_at')->nullable()->index(); // passports handed back, or from e-CLAB, uploaded to its portal
            $table->string('completed_by')->nullable();
            $table->date('closed_at')->nullable();
            $table->string('close_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'submitted_at']);
            $table->index(['status', 'approval_step']);
            $table->index(['contractor_id', 'status']);
        });

        // Each worker in the application, as they stood when it was made, and what JIM decided
        Schema::create('permit_renewal_workers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('permit_renewal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('worker_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('passport_no');
            $table->string('nationality');
            $table->date('date_of_birth')->nullable();
            $table->string('next_of_kin_name')->nullable();
            $table->string('next_of_kin_relationship')->nullable();
            $table->string('new_passport_no')->nullable();
            $table->date('new_passport_expires_at')->nullable();
            $table->string('permit_no')->nullable();
            $table->date('permit_expires_at')->nullable(); // the last permit date, if on record
            $table->date('new_permit_expires_at');
            $table->unsignedTinyInteger('renewal_year')->nullable();
            $table->string('outcome')->nullable(); // renewed, not_renewed
            $table->string('outcome_note')->nullable();
            $table->timestamps();

            $table->unique(['permit_renewal_id', 'worker_id']);
        });

        Schema::create('permit_renewal_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('permit_renewal_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('round');
            $table->string('step');
            $table->string('outcome'); // done, returned
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('by_name');
            $table->text('comment')->nullable();
            $table->dateTime('acted_at');
            $table->timestamps();
        });

        // What happened to the application (events), and notes to follow up, marked done when acted on
        Schema::create('permit_renewal_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('permit_renewal_id')->constrained()->cascadeOnDelete();
            $table->string('kind'); // event, note
            $table->dateTime('logged_at');
            $table->string('attend_by');
            $table->text('remarks');
            $table->text('action')->nullable();
            $table->string('action_by')->nullable();
            $table->date('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_renewal_logs');
        Schema::dropIfExists('permit_renewal_approval_steps');
        Schema::dropIfExists('permit_renewal_workers');
        Schema::dropIfExists('permit_renewals');

        Schema::create('permit_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->cascadeOnDelete();
            $table->string('reference_no')->unique();
            $table->unsignedInteger('workers_count');
            $table->string('status')->index();
            $table->date('submitted_at')->index();
            $table->date('completed_at')->nullable()->index();
            $table->timestamps();
        });
    }
};
