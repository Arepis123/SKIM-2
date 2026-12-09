<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * VDR part 3. Quotas come in three kinds, as on the legacy Quota page: CLAB's own approvals from KDN (general,
 * or case to case for one contractor), a contractor's own approval (client, one per workorder) and its Act 446
 * approval (the accommodation approved for the workers). A batch is submitted to FWCMS under a CLAB quota, then
 * goes through the Calling Visa, arrival, handover (its workers become Labour workers) and PLKS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vdr_quotas', function (Blueprint $table) {
            $table->string('kind')->default('client')->after('id')->index(); // clab, client, act446
            $table->string('type')->nullable()->after('kind'); // a CLAB quota's: clab, case_to_case
            $table->foreignId('contractor_id')->nullable()->after('vdr_workorder_id')->constrained()->nullOnDelete(); // a case-to-case CLAB quota's contractor
            $table->string('country')->nullable()->after('contractor_id'); // a CLAB quota for one source country; null: any
            $table->string('remarks')->nullable()->after('approval_no');
        });

        // CLAB's quotas belong to no workorder
        Schema::table('vdr_quotas', function (Blueprint $table) {
            $table->dropForeign(['vdr_workorder_id']);
        });
        Schema::table('vdr_quotas', function (Blueprint $table) {
            $table->unsignedBigInteger('vdr_workorder_id')->nullable()->change();
            $table->foreign('vdr_workorder_id')->references('id')->on('vdr_workorders')->cascadeOnDelete();
        });

        // Each workorder's Act 446 approval, the same as its quota approval until staff change it
        foreach (DB::table('vdr_quotas')->where('kind', 'client')->orderBy('id')->get() as $quota) {
            DB::table('vdr_quotas')->insert([
                'kind' => 'act446', 'vdr_workorder_id' => $quota->vdr_workorder_id, 'approval_no' => $quota->approval_no,
                'approved_count' => $quota->approved_count, 'approved_at' => $quota->approved_at, 'expires_at' => $quota->expires_at,
                'created_at' => $quota->created_at, 'updated_at' => $quota->updated_at,
            ]);
        }

        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->foreignId('clab_quota_id')->nullable()->after('vdr_workorder_id')->constrained('vdr_quotas')->nullOnDelete();
            $table->date('fwcms_submitted_at')->nullable()->after('approval_round');
            $table->date('visa_approved_at')->nullable()->after('fwcms_submitted_at');
            $table->date('arrived_at')->nullable()->after('visa_approved_at');
            $table->date('handed_over_at')->nullable()->after('arrived_at');
            $table->date('completed_at')->nullable()->index()->after('handed_over_at');
            $table->date('rejected_at')->nullable()->after('completed_at');
            $table->string('reject_reason')->nullable()->after('rejected_at');
        });

        // The Labour worker a batch worker became at handover
        Schema::table('vdr_batch_workers', function (Blueprint $table) {
            $table->foreignId('worker_id')->nullable()->after('vdr_biodata_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('vdr_batch_workers', fn (Blueprint $table) => $table->dropConstrainedForeignId('worker_id'));
        Schema::table('vdr_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('clab_quota_id');
            $table->dropColumn(['fwcms_submitted_at', 'visa_approved_at', 'arrived_at', 'handed_over_at', 'completed_at', 'rejected_at', 'reject_reason']);
        });

        DB::table('vdr_quotas')->where('kind', '!=', 'client')->delete();
        Schema::table('vdr_quotas', function (Blueprint $table) {
            $table->dropForeign(['vdr_workorder_id']);
        });
        Schema::table('vdr_quotas', function (Blueprint $table) {
            $table->unsignedBigInteger('vdr_workorder_id')->nullable(false)->change();
            $table->foreign('vdr_workorder_id')->references('id')->on('vdr_workorders')->cascadeOnDelete();
            $table->dropConstrainedForeignId('contractor_id');
            $table->dropColumn(['kind', 'type', 'country', 'remarks']);
        });
    }
};
