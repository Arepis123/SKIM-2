<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The CEO's approval in SKIM now issues the special passes (the user, 19 Dec 2026): no signed letter is printed and
 * uploaded any more. Applications the CEO approved that were still waiting for the letter get their passes as of the
 * day the CEO approved, each valid for SpecialPassApplication::VALID_DAYS days, as SpecialPassApplication::approve()
 * gives them. Nothing to undo: the letters they waited for are no longer asked for.
 */
return new class extends Migration
{
    private const VALID_DAYS = 30;

    public function up(): void
    {
        $waiting = DB::table('special_pass_applications')
            ->where('approval_status', 'approved')->whereNull('approved_at')->where('cancelled', false)
            ->orderBy('id')->get(['id', 'updated_at']);

        foreach ($waiting as $application) {
            $decidedAt = DB::table('approval_requests')
                ->where('subject_type', 'special_pass')->where('subject_id', $application->id)->where('status', 'approved')
                ->orderByDesc('id')->value('decided_at');
            $on = Carbon::parse($decidedAt ?? $application->updated_at ?? now())->startOfDay();

            DB::table('special_pass_applications')->where('id', $application->id)->update(['approved_at' => $on->toDateString()]);
            foreach (DB::table('special_passes')->where('application_id', $application->id)->pluck('id') as $passId) {
                DB::table('special_passes')->where('id', $passId)->update([
                    'issued_at' => $on->toDateString(),
                    'expires_at' => $on->copy()->addDays(self::VALID_DAYS)->toDateString(),
                    'pass_no' => sprintf('SP%02d%06d', $on->year % 100, $passId),
                ]);
            }
        }
    }

    public function down(): void {}
};
