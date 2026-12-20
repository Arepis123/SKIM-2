<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Outsource renewal (Renewal module): renewing the work permits of CLAB's outsource workers, an arrival batch at a time,
 * as the legacy outsource renewal workorder kept it, with FOMEMA done by CLAB and the payment requests to Immigration.
 * Approval steps and the tracking log work as the PLKS renewal's do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outsource_renewals', function (Blueprint $table) {
            $table->id();
            $table->string('workorder_no')->unique(); // one running number with VDR workorders and PLKS renewals
            $table->unsignedInteger('arrival_batch_no')->nullable()->index();
            $table->date('entered_on')->nullable(); // the arrival batch's entry date
            $table->string('nationality');
            $table->string('status');
            $table->string('approval_step')->nullable(); // the step waiting, while in approval
            $table->unsignedInteger('approval_round')->default(0);
            $table->date('submitted_at'); // the date opened
            $table->string('person_in_charge')->nullable(); // who marked it processed
            $table->string('created_by');
            $table->unsignedInteger('workers_count')->default(0);
            $table->unsignedInteger('renewed_count')->nullable();
            $table->date('completed_at')->nullable()->index();
            $table->string('completed_by')->nullable();
            $table->date('closed_at')->nullable();
            $table->string('close_reason')->nullable();
            $table->dateTime('done_at')->nullable()->index();
            $table->string('done_by')->nullable();
            $table->foreignId('done_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('done_note')->nullable();
            $table->timestamps();

            $table->index(['status', 'submitted_at']);
            $table->index(['status', 'approval_step']);
        });

        // Each worker, as they stood when the renewal was opened, and each step after the CEO's approval
        Schema::create('outsource_renewal_workers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outsource_renewal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('worker_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contractor_id')->nullable()->constrained()->nullOnDelete(); // where they were placed
            $table->string('name');
            $table->string('passport_no');
            $table->string('nationality');
            $table->date('date_of_birth')->nullable();
            $table->string('permit_no')->nullable();
            $table->date('permit_expires_at')->nullable();
            $table->date('new_permit_expires_at');
            $table->unsignedTinyInteger('renewal_year')->nullable();
            $table->string('new_passport_no')->nullable();
            $table->date('new_passport_expires_at')->nullable();
            $table->string('fomema_status')->nullable(); // registered, suitable, unfit, appealed
            $table->date('fomema_registered_at')->nullable();
            $table->string('fomema_clinic')->nullable();
            $table->date('fomema_result_at')->nullable();
            $table->date('fomema_appealed_at')->nullable();
            $table->string('fomema_by')->nullable();
            $table->string('stage')->nullable(); // after the CEO's approval
            $table->string('hold_reason')->nullable();
            $table->date('held_at')->nullable();
            $table->string('held_by')->nullable();
            $table->date('fwcms_submitted_at')->nullable();
            $table->string('fwcms_submitted_by')->nullable();
            $table->string('fwcms_note')->nullable();
            $table->date('paid_at')->nullable(); // the Lanjutan payment
            $table->date('epass_received_at')->nullable();
            $table->string('epass_received_by')->nullable();
            $table->string('outcome')->nullable(); // renewed, not_renewed, not_submitted, com
            $table->string('outcome_note')->nullable();
            $table->date('tp_received_at')->nullable();
            $table->string('tp_received_by')->nullable();
            $table->date('completed_at')->nullable();
            $table->string('completed_by')->nullable();
            $table->string('completed_via')->nullable(); // eclab, clab
            $table->string('status_before')->nullable();
            $table->string('substatus_before')->nullable();
            $table->timestamps();

            $table->unique(['outsource_renewal_id', 'worker_id']);
            $table->index(['stage', 'hold_reason']);
        });

        Schema::create('outsource_renewal_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outsource_renewal_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('round');
            $table->string('step');
            $table->string('outcome'); // done, returned
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('by_name');
            $table->text('comment')->nullable();
            $table->dateTime('acted_at');
            $table->timestamps();
        });

        Schema::create('outsource_renewal_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outsource_renewal_id')->constrained()->cascadeOnDelete();
            $table->string('kind'); // event, note
            $table->dateTime('logged_at');
            $table->string('attend_by');
            $table->text('remarks');
            $table->text('action')->nullable();
            $table->string('action_by')->nullable();
            $table->date('completed_at')->nullable();
            $table->timestamps();
        });

        // Payment requests to Immigration (FPX on the FWCMS portal), at most RM 50,000 each: FOMEMA or Lanjutan
        Schema::create('payment_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outsource_renewal_id')->constrained()->cascadeOnDelete();
            $table->string('reference_no')->unique();
            $table->string('purpose'); // fomema, lanjutan
            $table->decimal('amount_per_worker', 10, 2);
            $table->unsignedInteger('workers_count');
            $table->decimal('total_amount', 12, 2);
            $table->string('status'); // draft, in_approval, approved, paid, cancelled
            $table->string('approval_step')->nullable();
            $table->unsignedInteger('approval_round')->default(0);
            $table->foreignId('requested_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('requested_by');
            $table->date('paid_at')->nullable();
            $table->string('paid_by')->nullable();
            $table->string('payment_ref')->nullable();
            $table->date('cancelled_at')->nullable();
            $table->string('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'approval_step']);
        });

        Schema::create('payment_request_workers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('outsource_renewal_worker_id')->constrained()->cascadeOnDelete();

            $table->unique(['payment_request_id', 'outsource_renewal_worker_id'], 'payment_request_workers_unique');
        });

        Schema::create('payment_request_approval_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('round');
            $table->string('step');
            $table->string('outcome'); // done, returned
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('by_name');
            $table->text('comment')->nullable();
            $table->dateTime('acted_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_request_approval_steps');
        Schema::dropIfExists('payment_request_workers');
        Schema::dropIfExists('payment_requests');
        Schema::dropIfExists('outsource_renewal_logs');
        Schema::dropIfExists('outsource_renewal_approval_steps');
        Schema::dropIfExists('outsource_renewal_workers');
        Schema::dropIfExists('outsource_renewals');
    }
};
