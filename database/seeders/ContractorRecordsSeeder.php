<?php

namespace Database\Seeders;

use App\Models\Contractor;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Sample status history, special passes and documents for each contractor (fictional, deterministic).
 * Status history ends at the contractor's current status.
 */
class ContractorRecordsSeeder extends Seeder
{
    private const OFFICERS = ['Nor Hayati Ahmad', 'Faizal Rahim', 'Lim Siew Peng', 'Ravi Chandran', 'Aida Kamaruddin'];

    /** Given names and family names per nationality, combined into unique worker names. */
    private const WORKERS = [
        'Indonesia' => [['Budi', 'Agus', 'Dedi', 'Slamet', 'Joko', 'Hendra', 'Rudi', 'Wahyu'], ['Santoso', 'Setiawan', 'Kurniawan', 'Riyadi', 'Susilo', 'Wijaya', 'Pratama']],
        'Bangladesh' => [['Md. Rahim', 'Abdul', 'Shahidul', 'Md. Jahangir', 'Rafiqul', 'Md. Kamal'], ['Uddin', 'Karim', 'Islam', 'Alam', 'Hasan', 'Hossain']],
        'Nepal' => [['Ram Bahadur', 'Bishnu', 'Hari', 'Krishna', 'Dil'], ['Thapa', 'Gurung', 'Tamang', 'Magar', 'Rai']],
        'Myanmar' => [['Aung', 'Zaw Min', 'Kyaw', 'Thant', 'Min'], ['Kyaw', 'Htet', 'Soe', 'Zin', 'Naing']],
        'India' => [['Prakash', 'Selvam', 'Ganesh', 'Suresh'], ['Kumar', 'Murugan', 'Rao', 'Pillai']],
        'Vietnam' => [['Nguyen Van', 'Tran Minh', 'Le Van', 'Pham Quoc'], ['Hung', 'Duc', 'Thanh', 'Long']],
    ];

    private const PASS_REASONS = ['Pending repatriation', 'Change of employer', 'Pending permit renewal', 'Court proceedings', 'Medical treatment'];

    /** One sample CEO approval letter, attached to every seeded approved application. */
    private const SAMPLE_APPROVAL_LETTER = 'special-pass-letters/samples/approval-letter.pdf';

    public function run(): void
    {
        mt_srand(6064);
        Storage::put(self::SAMPLE_APPROVAL_LETTER, file_get_contents(database_path('seeders/files/sample-approval-letter.pdf')));

        foreach (Contractor::orderBy('id')->get() as $contractor) {
            $contractor->statusChanges()->delete();
            $contractor->specialPasses()->delete();
            $contractor->specialPassApplications()->delete();
            $contractor->documents()->delete();
            $contractor->workerRecords()->delete();
            $contractor->membershipRenewals()->delete();

            $this->seedMembership($contractor);
            $workers = $this->seedWorkers($contractor);
            $this->seedStatusHistory($contractor);
            $this->seedSpecialPasses($contractor, $workers);

            // Same rule as the daily job: an active contractor with an expired permit is suspended.
            $contractor->suspendForExpiredPermits();
            $this->seedDocuments($contractor);
        }
    }

    /**
     * Back-to-back membership terms from the registration date until today. Mostly 1–3 years, sometimes longer.
     * Expired contractors (and a few others) let the latest term lapse.
     */
    private function seedMembership(Contractor $c): void
    {
        if ($c->status === 'pending') {
            return;
        }

        $terms = [1, 1, 1, 1, 2, 2, 3, 3, 4, 5, 5, 10, 12];
        $start = $c->registered_at->copy();
        $renewals = [];

        do {
            $years = $terms[mt_rand(0, count($terms) - 1)];
            $end = $start->copy()->addYears($years)->subDay();
            $renewals[] = [$years, $start, $end];
            $start = $end->copy()->addDay();
        } while ($end->lt(today()));

        // Lapse: drop the term that covers today, so the previous one has ended.
        if (count($renewals) > 1 && ($c->status === 'expired' || mt_rand(1, 7) === 1)) {
            array_pop($renewals);
        }

        foreach ($renewals as [$years, $start, $end]) {
            $renewal = $c->membershipRenewals()->create([
                'years' => $years,
                'amount' => Contractor::MEMBERSHIP_TERMS[$years],
                'starts_at' => $start->toDateString(),
                'ends_at' => $end->toDateString(),
                'paid_at' => $start->copy()->subDays(mt_rand(0, 20))->max($c->registered_at)->toDateString(),
                'renewed_by' => self::OFFICERS[mt_rand(0, count(self::OFFICERS) - 1)],
            ]);
            $renewal->assignInvoiceNo();
        }

        $c->update([
            'membership_expires_at' => $end = end($renewals)[2],
            'membership_status' => $end->lt(today()) ? 'expired' : 'active',
        ]);
    }

    private function seedStatusHistory(Contractor $c): void
    {
        $officer = fn () => self::OFFICERS[mt_rand(0, count(self::OFFICERS) - 1)];
        $permitReason = fn (int $n) => "Worker permit expired without an update to CLAB ({$n} ".str('worker')->plural($n).').';

        // [from, to, reason, changed by, fixed date or null]
        $steps = [[null, 'pending', 'New registration submitted.', $c->pic_name, null]];

        if ($c->status !== 'pending') {
            $steps[] = ['pending', 'active', 'Documents verified. Registration approved.', $officer(), null];
        }

        // Some active contractors were suspended once for expired permits, then reinstated.
        if ($c->status === 'active' && mt_rand(1, 4) === 1) {
            $steps[] = ['active', 'suspended', $permitReason(mt_rand(1, 3)), Contractor::SYSTEM_USER, null];
            $steps[] = ['suspended', 'active', 'Permits updated with CLAB. Suspension lifted.', $officer(), null];
        }

        // Suspended contractors: suspended by SKIM the day after the first permit expired.
        if ($c->status === 'suspended') {
            $expired = $c->workersWithExpiredPermits()->get();
            $steps[] = ['active', 'suspended', $permitReason($expired->count()), Contractor::SYSTEM_USER, $expired->first()->permit_expires_at->copy()->addDay()->setTime(0, 30)];
        }

        if ($c->status === 'expired') {
            $steps[] = ['active', 'expired', 'Registration not renewed before the expiry date.', $officer(), null];
        }

        $at = $c->registered_at->copy()->setTime(mt_rand(9, 16), mt_rand(0, 59));

        foreach ($steps as $i => [$from, $to, $reason, $by, $fixed]) {
            if ($i > 0) {
                $at = match (true) {
                    $fixed && $fixed->gt($at) => $fixed,
                    // The daily job runs at 00:30: suspend at the first run after the previous step.
                    (bool) $fixed => $at->copy()->addDay()->setTime(0, 30),
                    default => $at->copy()->addDays(mt_rand(5, 300))->setTime(mt_rand(9, 16), mt_rand(0, 59)),
                };
                if ($at->gt(now())) {
                    $at = $fixed ? today()->setTime(0, 30) : now()->subDays(count($steps) - $i)->setTime(10, 0);
                }
            }

            if ($by === Contractor::SYSTEM_USER) {
                $at = $at->copy()->setTime(0, 30);
            }

            $c->statusChanges()->create([
                'from_status' => $from,
                'to_status' => $to,
                'reason' => $reason,
                'changed_by' => $by,
                'changed_at' => $at,
            ]);
        }
    }

    /** 6–45 sample foreign workers; the contractor's worker count matches what is on record. */
    private function seedWorkers(Contractor $c): array
    {
        $workers = [];
        $used = [];

        // A registration still pending approval has no workers placed with it yet.
        for ($i = 0, $n = $c->status === 'pending' ? 0 : mt_rand(6, 45); $i < $n; $i++) {
            $nationality = array_rand(self::WORKERS);
            [$given, $family] = self::WORKERS[$nationality];

            do {
                $name = $given[mt_rand(0, count($given) - 1)].' '.$family[mt_rand(0, count($family) - 1)];
            } while (isset($used[$name]));
            $used[$name] = true;
            $enteredDaysAgo = mt_rand(60, 3300);

            $workers[] = $c->workerRecords()->create([
                'name' => $name,
                'passport_no' => chr(mt_rand(65, 90)).sprintf('%07d', mt_rand(0, 9999999)),
                // EP + 15 digits + letter + 2 digits, like CLAB's sample EP900516228180525F09.
                'permit_no' => sprintf('EP%06d%09d%s%02d', mt_rand(0, 999999), mt_rand(0, 999999999), chr(mt_rand(65, 90)), mt_rand(0, 99)),
                'passport_expires_at' => today()->addDays(mt_rand(45, 2400))->toDateString(),
                'nationality' => $nationality,
                // About a quarter are outsourced through CLAB; the rest are the contractor's own (normal).
                'type' => mt_rand(1, 4) === 1 ? 'outsource' : 'normal',
                'entered_at' => today()->subDays($enteredDaysAgo)->toDateString(),
                'permit_expires_at' => today()->addDays(mt_rand(20, 540))->toDateString(),
                // Added to SKIM some time in the last two years, never before the worker entered Malaysia.
                'created_at' => now()->subDays(mt_rand(0, min($enteredDaysAgo, 730)))->subMinutes(mt_rand(0, 600)),
            ]);
        }

        // Expired permits not updated with CLAB: every suspended contractor, and a few active ones
        // (which the suspension rule then picks up).
        $expired = match (true) {
            $c->status === 'suspended' => mt_rand(1, 3),
            $c->status === 'active' && mt_rand(1, 8) === 1 => 1,
            default => 0,
        };
        foreach (array_slice($workers, 0, $expired) as $worker) {
            // Permit renewal is the contractor's job only for normal workers.
            $worker->update(['type' => 'normal', 'permit_expires_at' => today()->subDays(mt_rand(3, 90))->toDateString(), 'substatus' => 'Permit Expired']);
        }

        // Most workers are HIRED; a few have left (inactive) or are in another active stage.
        // Only those after the expired-permit workers are picked, so suspensions stay tied to active workers.
        foreach (array_slice($workers, $expired) as $worker) {
            $roll = mt_rand(1, 20);
            if ($roll <= 2) {
                $gone = ['Runaway', 'Com/Deported', 'Com-Repatriasi', 'Leave With Notice', 'Leave Without Notice', 'Cancel Permit', 'Unfit'];
                $worker->update(['status' => 'inactive', 'substatus' => $gone[array_rand($gone)]]);
            } elseif ($roll === 3) {
                $stage = ['Renewal In-Progress', 'Rehiring', 'Rekalibrasi'];
                $worker->update(['substatus' => $stage[array_rand($stage)]]);
            }
        }

        $c->update(['workers' => count($workers)]);

        // Special passes only go to workers still with the contractor. (Workers just created have no status
        // in memory yet: the database default, active, applies.)
        return array_values(array_filter($workers, fn ($w) => $w->status !== 'inactive'));
    }

    /** 0–4 applications, each for 1–3 different workers. The newest may still be awaiting approval. */
    private function seedSpecialPasses(Contractor $c, array $workers): void
    {
        shuffle($workers);
        $apps = mt_rand(0, 4);
        $applied = today()->subDays(mt_rand(100, 160));

        for ($i = 0; $i < $apps && $workers; $i++) {
            $applied = $applied->copy()->addDays(mt_rand(10, 40))->min(today());
            // About a third of contractors have their newest application still awaiting approval.
            $pending = $i === $apps - 1 && mt_rand(1, 3) === 1;
            if ($pending) {
                $applied = today()->subDays(mt_rand(0, 6));
            }
            $approved = $pending ? null : $applied->copy()->addDays(mt_rand(1, 4))->min(today());

            $app = $c->specialPassApplications()->create([
                'reason' => self::PASS_REASONS[mt_rand(0, count(self::PASS_REASONS) - 1)],
                'applied_at' => $applied->toDateString(),
                'approved_at' => $approved?->toDateString(),
                'cancelled' => ! $pending && mt_rand(1, 12) === 1,
                'applied_by' => $c->pic_name,
                'approval_status' => $approved ? 'approved' : 'pending',
                'approval_letter_path' => $approved ? self::SAMPLE_APPROVAL_LETTER : null,
                'approval_letter_name' => $approved ? 'Approval letter.pdf' : null,
                'approval_letter_uploaded_by' => $approved ? self::OFFICERS[mt_rand(0, count(self::OFFICERS) - 1)] : null,
                'approval_letter_uploaded_at' => $approved?->copy()->setTime(mt_rand(9, 16), mt_rand(0, 59)),
            ]);
            $app->assignReferenceNo();

            foreach (array_splice($workers, 0, mt_rand(1, 3)) as $worker) {
                $pass = $c->specialPasses()->create([
                    'application_id' => $app->id,
                    'worker_id' => $worker->id,
                    'worker_name' => $worker->name,
                    'passport_no' => $worker->passport_no,
                    'nationality' => $worker->nationality,
                    'issued_at' => $approved?->toDateString(),
                    'expires_at' => $approved?->copy()->addDays(30)->toDateString(),
                ]);

                if ($approved) {
                    $pass->update(['pass_no' => sprintf('SP%02d%06d', $approved->year % 100, $pass->id)]);
                }
            }
        }
    }

    private function seedDocuments(Contractor $c): void
    {
        $slug = str($c->name)->before(' Sdn')->before(' Bhd')->before(' Enterprise')->slug('_');
        $docs = [
            ['SSM certificate of incorporation', 'ssm', "{$slug}_ssm_certificate.pdf", $c->registered_at],
            ['SSM company profile (e-Info)', 'ssm', "{$slug}_ssm_einfo.pdf", $c->registered_at],
            ["CIDB registration certificate ({$c->cidb_grade})", 'cidb', "{$slug}_cidb_ppk.pdf", $c->cidb_expires_at?->copy()->subYears(3) ?? $c->registered_at],
            ['Bank statement (last 3 months)', 'finance', "{$slug}_bank_statement.pdf", today()->subDays(mt_rand(10, 200))],
        ];

        // Only approved members have a membership certificate.
        if ($c->membership_expires_at) {
            $docs[] = ['CLAB membership certificate', 'clab', "{$slug}_clab_membership.pdf", $c->membershipRenewals()->first()->paid_at];
        }

        if (mt_rand(0, 1)) {
            $docs[] = ['Latest audited accounts', 'finance', "{$slug}_audited_accounts.pdf", today()->subDays(mt_rand(30, 300))];
        }

        foreach ($docs as [$name, $type, $file, $date]) {
            $date = $date->copy()->min(today())->setTime(mt_rand(9, 17), mt_rand(0, 59));

            $c->documents()->create([
                'name' => $name,
                'type' => $type,
                'file_name' => $file,
                'size' => mt_rand(80, 3500) * 1024,
                'path' => null,
                'status' => $date->gt(today()->subDays(14)) ? 'pending' : (mt_rand(1, 12) === 1 ? 'rejected' : 'verified'),
                'uploaded_by' => $c->pic_name,
                'uploaded_at' => $date,
            ]);
        }
    }
}
