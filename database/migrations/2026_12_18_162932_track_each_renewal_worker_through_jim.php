<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * After the CEO's approval each worker in a renewal goes on alone (the user, 18 Dec 2026): one stuck at Immigration
 * (a Special Pass pending, or on the Senarai Syak) is put on hold while the others go to JIM, and those back from JIM
 * are finished without waiting. So what happens after the approval is kept on each worker: their stage (a
 * PermitRenewal::STAGES key from approved to completed), the hold, and each step's date and who did it. The renewal
 * keeps only when its last worker finished (completed_at) and how many were renewed.
 *
 * Renewals already past the approval follow suit: each worker gets the renewal's stage and dates. A worker JIM did not
 * renew needs no CIDB temporary pass: at the counter their passport still goes back, and from e-CLAB nothing more is done.
 */
return new class extends Migration
{
    /** @var list<string> the renewal's step columns that move to its workers */
    private const MOVED = [
        'jim_submitted_at', 'jim_submitted_by', 'jim_submission_note', 'jim_received_at', 'jim_received_by', 'jim_ref_no',
        'tp_received_at', 'tp_received_by', 'contractor_told_at', 'contractor_told_by', 'contractor_told_via',
        'handover_type', 'courier_tracking_no',
    ];

    public function up(): void
    {
        Schema::table('permit_renewal_workers', function (Blueprint $table) {
            $table->string('stage')->nullable()->index()->after('renewal_year'); // after the CEO's approval
            $table->string('hold_reason')->nullable()->after('stage'); // special_pass, senarai_syak
            $table->date('held_at')->nullable()->after('hold_reason');
            $table->string('held_by')->nullable()->after('held_at');
            $table->date('jim_submitted_at')->nullable();
            $table->string('jim_submitted_by')->nullable();
            $table->string('jim_submission_note')->nullable();
            $table->date('jim_received_at')->nullable();
            $table->string('jim_received_by')->nullable();
            $table->string('jim_ref_no')->nullable();
            $table->date('tp_received_at')->nullable();
            $table->string('tp_received_by')->nullable();
            $table->date('contractor_told_at')->nullable();
            $table->string('contractor_told_by')->nullable();
            $table->string('contractor_told_via')->nullable();
            $table->date('completed_at')->nullable(); // handed back at the counter, or uploaded to e-CLAB
            $table->string('completed_by')->nullable();
            $table->string('handover_type')->nullable();
            $table->string('courier_tracking_no')->nullable();
        });

        $stages = ['approved', 'submitted', 'jim_received', 'tp_received', 'contractor_told', 'completed'];
        DB::table('permit_renewals')->whereIn('status', $stages)->orderBy('id')->each(function (object $renewal) {
            $fromEclab = $renewal->eclab_no !== null;
            foreach (DB::table('permit_renewal_workers')->where('permit_renewal_id', $renewal->id)->get() as $worker) {
                $notRenewed = $worker->outcome === 'not_renewed';
                $stage = match (true) {
                    $notRenewed && $fromEclab => 'completed',
                    $notRenewed && $renewal->status === 'jim_received' => 'tp_received',
                    default => $renewal->status,
                };
                $finished = $stage === 'completed';

                DB::table('permit_renewal_workers')->where('id', $worker->id)->update([
                    'stage' => $stage,
                    'jim_submitted_at' => $renewal->jim_submitted_at, 'jim_submitted_by' => $renewal->jim_submitted_by,
                    'jim_submission_note' => $renewal->jim_submission_note,
                    'jim_received_at' => $renewal->jim_received_at, 'jim_received_by' => $renewal->jim_received_by, 'jim_ref_no' => $renewal->jim_ref_no,
                    'tp_received_at' => $notRenewed ? null : $renewal->tp_received_at, 'tp_received_by' => $notRenewed ? null : $renewal->tp_received_by,
                    'contractor_told_at' => $renewal->contractor_told_at, 'contractor_told_by' => $renewal->contractor_told_by,
                    'contractor_told_via' => $renewal->contractor_told_via,
                    'completed_at' => $finished ? ($renewal->completed_at ?? $renewal->jim_received_at) : null,
                    'completed_by' => $finished ? ($renewal->completed_by ?? $renewal->jim_received_by) : null,
                    'handover_type' => $renewal->status === 'completed' ? $renewal->handover_type : null,
                    'courier_tracking_no' => $renewal->status === 'completed' ? $renewal->courier_tracking_no : null,
                ]);
            }
        });

        // From e-CLAB with no permit renewed: nothing more to do, so it is complete
        DB::table('permit_renewals')->whereIn('status', ['jim_received', 'tp_received'])->whereNotNull('eclab_no')
            ->whereNotExists(fn ($q) => $q->from('permit_renewal_workers')->whereColumn('permit_renewal_id', 'permit_renewals.id')->where('stage', '!=', 'completed'))
            ->update(['status' => 'completed', 'completed_at' => DB::raw('jim_received_at'), 'completed_by' => DB::raw('jim_received_by')]);

        Schema::table('permit_renewals', function (Blueprint $table) {
            $table->dropColumn(self::MOVED);
        });
    }

    public function down(): void
    {
        Schema::table('permit_renewals', function (Blueprint $table) {
            $table->date('jim_submitted_at')->nullable();
            $table->string('jim_submitted_by')->nullable();
            $table->string('jim_submission_note')->nullable();
            $table->date('jim_received_at')->nullable();
            $table->string('jim_received_by')->nullable();
            $table->string('jim_ref_no')->nullable();
            $table->date('tp_received_at')->nullable();
            $table->string('tp_received_by')->nullable();
            $table->date('contractor_told_at')->nullable();
            $table->string('contractor_told_by')->nullable();
            $table->string('contractor_told_via')->nullable();
            $table->string('handover_type')->nullable();
            $table->string('courier_tracking_no')->nullable();
        });

        // Each step as its first worker had it
        DB::table('permit_renewals')->orderBy('id')->each(function (object $renewal) {
            $workers = DB::table('permit_renewal_workers')->where('permit_renewal_id', $renewal->id)->orderBy('id')->get();
            $first = fn (string $column) => $workers->whereNotNull($column)->first()?->{$column};
            DB::table('permit_renewals')->where('id', $renewal->id)->update(collect(self::MOVED)->mapWithKeys(fn (string $column) => [$column => $first($column)])->all());
        });

        Schema::table('permit_renewal_workers', function (Blueprint $table) {
            $table->dropIndex(['stage']);
            $table->dropColumn(['stage', 'hold_reason', 'held_at', 'held_by', ...self::MOVED, 'completed_at', 'completed_by']);
        });
    }
};
