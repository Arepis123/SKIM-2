<?php

namespace Database\Seeders;

use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\Contractor;
use App\Models\Recruiter;
use App\Models\User;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrDocument;
use App\Models\VdrLog;
use App\Models\VdrQuota;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use App\Notifications\ApprovalDecided;
use App\Notifications\ApprovalRequested;
use App\Notifications\VdrBatchNotice;
use App\Support\OptionLists;
use App\Support\OutsourceContract;
use App\Support\PhoneNumber;
use App\Support\StatusLists;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * VDR sample data, all made up. Every active contractor has a workorder (a few have two) from the last
 * 16 months, with its quota approval, its Act 446 approval (now and then for fewer workers) and batches. Older
 * batches are further along: drafts are a few days old, completed ones months old. Some workers did not turn
 * up (PTM); the batch after one with PTM workers is a replacement batch. About one workorder in four is for Outsource workers, the rest for Normal:
 * their batches' workers come on an eVisa instead of a Calling Visa, and go to the contractor on CLAB's 12-month
 * contract (generated before the handover; half the outsource batches still waiting for their handover have it
 * already). Each worker's own contract row comes from WorkerContractSeeder. In a few batches that arrived, a worker is
 * still to come.
 *
 * CLAB's own quotas (CLAB_QUOTAS): each batch went to FWCMS under the valid one expiring soonest with room for
 * it (a case-to-case quota for its contractor first), so the older ones are used up or expired. Workers handed
 * over to their contractor are in Labour, with their permit once their PLKS is received; a rerun removes them first.
 *
 * Documents (samples, no file behind them): each workorder's letters, with its basic required documents ticked
 * off (the agreement with CLAB only from a new employer), and each batch's files as it reached each stage.
 *
 * Approval: every batch past its draft was ticked Received and Processed by the first member of each status list, and
 * went through the approval steps of its setup, each decided by its approver (see DatabaseSeeder). Some batches were
 * returned for correction once before going through; a few drafts have just been returned. Batches in approval wait at a
 * step, and its approver has the request in their notifications. Each workorder and batch has its tracking log: what happened,
 * and a few notes to follow up, some marked done.
 *
 * Set cases: the first workorder repeats the legacy system's example (a quota of 5, used by a batch of 2 and
 * then a batch of 3, nothing left); one quota has expired with places unused; one expires within 60 days;
 * one workorder has a draft batch; seven workorders have a recent batch at each point before, in and after approval
 * (RECENT_CASES). Runs after NotificationSeeder (which clears every approval request);
 * safe to run again on its own.
 */
class VdrSeeder extends Seeder
{
    private const OFFICERS = ['Nor Hayati Ahmad', 'Faizal Rahim', 'Lim Siew Peng', 'Aida Kamaruddin', 'Chong Mei Ling'];

    /** Given names and family names per country, combined into worker names. */
    private const NAMES = [
        'Indonesia' => [
            ['Budi', 'Agus', 'Dedi', 'Slamet', 'Joko', 'Hendra', 'Rudi', 'Wahyu', 'Eko', 'Bambang', 'Teguh', 'Yusuf', 'Arif', 'Sigit', 'Rahmat', 'Fajar', 'Iwan', 'Suparman', 'Dani', 'Andi'],
            ['Santoso', 'Setiawan', 'Kurniawan', 'Riyadi', 'Susilo', 'Wijaya', 'Pratama', 'Hidayat', 'Saputra', 'Nugroho', 'Purnomo', 'Gunawan'],
        ],
        'Bangladesh' => [
            ['Md. Rahim', 'Abdul', 'Shahidul', 'Md. Jahangir', 'Rafiqul', 'Md. Kamal', 'Md. Sohel', 'Nurul', 'Anwar', 'Md. Faruk', 'Md. Habib', 'Jamal', 'Md. Shafiq', 'Kabir'],
            ['Uddin', 'Karim', 'Islam', 'Alam', 'Hasan', 'Hossain', 'Miah', 'Sarker', 'Ahmed', 'Rahman'],
        ],
        'Nepal' => [
            ['Ram Bahadur', 'Bishnu', 'Hari', 'Krishna', 'Dil', 'Suman', 'Prem', 'Bikash', 'Dipak', 'Santosh', 'Gopal'],
            ['Thapa', 'Gurung', 'Tamang', 'Magar', 'Rai', 'Shrestha', 'Limbu', 'Karki'],
        ],
        'Myanmar' => [
            ['Aung', 'Zaw Min', 'Kyaw', 'Thant', 'Min', 'Htun', 'Myo', 'Ko Ko', 'Than', 'Win'],
            ['Kyaw', 'Htet', 'Soe', 'Zin', 'Naing', 'Oo', 'Lwin', 'Tun'],
        ],
        'India' => [
            ['Prakash', 'Selvam', 'Ganesh', 'Suresh', 'Ravi', 'Mani', 'Arjun', 'Velu', 'Anand'],
            ['Kumar', 'Murugan', 'Rao', 'Pillai', 'Singh', 'Reddy'],
        ],
        'Vietnam' => [
            ['Nguyen Van', 'Tran Minh', 'Le Van', 'Pham Quoc', 'Hoang Van', 'Vu Duc'],
            ['Hung', 'Duc', 'Thanh', 'Long', 'Nam', 'Tuan'],
        ],
    ];

    /** How often each country comes up (percent). */
    private const COUNTRY_WEIGHTS = ['Indonesia' => 35, 'Bangladesh' => 25, 'Nepal' => 15, 'Myanmar' => 12, 'India' => 8, 'Vietnam' => 5];

    private const PASSPORT_PREFIXES = ['Indonesia' => 'C', 'Bangladesh' => 'BX', 'Nepal' => 'PA', 'Myanmar' => 'MC', 'India' => 'V', 'Vietnam' => 'N'];

    /** Recruitment agencies per country (made-up names). */
    private const RECRUITERS = [
        'Indonesia' => ['PT Cahaya Karya Nusantara', 'PT Mitra Tenaga Sejahtera', 'PT Bina Insan Mandiri'],
        'Bangladesh' => ['Padma Bridge Overseas Ltd', 'Sonali Horizon Manpower'],
        'Nepal' => ['Himal Crest Manpower Pvt Ltd', 'Annapurna Link Overseas'],
        'Myanmar' => ['Golden Lotus Recruitment Co', 'Ayeyar Star Overseas'],
        'India' => ['Coromandel Skill Placements'],
        'Vietnam' => ['Saigon Bridge Workforce JSC'],
    ];

    private const QUOTA_SIZES = [5, 8, 10, 10, 12, 15, 15, 20, 25, 30, 40];

    /**
     * CLAB's quota approvals from KDN: [approved days ago, workers approved, type, for whom, remarks]. For whom:
     * a source country for a general quota (or null for any), or for a case-to-case quota the set case
     * (plan() $case) whose contractor it is for.
     *
     * @var list<array{0: int, 1: int, 2: string, 3: string|int|null, 4: ?string}>
     */
    private const CLAB_QUOTAS = [
        [520, 80, 'clab', null, 'General quota.'],
        [430, 40, 'clab', 'Bangladesh', 'Workers from Bangladesh only.'],
        [400, 20, 'case_to_case', 1, 'Highway package; case to case.'],
        [330, 70, 'clab', null, 'General quota.'],
        [250, 30, 'clab', null, 'Additional quota for the second half of the year.'],
        [200, 120, 'clab', null, 'General quota.'],
        [120, 25, 'case_to_case', 10, 'Hospital project; case to case.'],
        [60, 50, 'clab', 'Nepal', 'Workers from Nepal only.'],
        [25, 200, 'clab', null, 'General quota.'],
    ];

    /** Where a workorder's workers will live (its Act 446 approval's remarks). */
    private const ACCOMMODATION = ['Centralised labour quarters near the site.', 'Rented hostel, 10 minutes from the site.', "The contractor's own workers' quarters.", null, null];

    /**
     * Set cases 4 to 10: a workorder with an older batch and a recent one, registered $days ago and now waiting to be
     * received or processed, or at an approval step, returned at one, or approved.
     *
     * @var array<int, array{days: int, stop?: array{0: string, 1: string}, status?: string}>
     */
    private const RECENT_CASES = [
        4 => ['days' => 2, 'stop' => ['wait', 'received']],
        5 => ['days' => 3, 'stop' => ['wait', 'processed']],
        6 => ['days' => 4, 'stop' => ['wait', 'hou_verified']],
        7 => ['days' => 5, 'stop' => ['wait', 'finance_verified']],
        8 => ['days' => 6, 'stop' => ['wait', 'ceo_approved']],
        9 => ['days' => 5, 'stop' => ['return', 'hou_verified']],
        10 => ['days' => 10, 'status' => 'approved'],
    ];

    /** How far a batch has gone: later stages fill in more of each worker. */
    private const RANK = ['draft' => 0, 'in_approval' => 1, 'approved' => 1, 'rejected' => 2, 'submitted' => 2, 'visa_approved' => 3, 'closed' => 3, 'arrived' => 4, 'handed_over' => 5, 'completed' => 6];

    private const CLOSE_REASONS = [
        'The contractor withdrew the application; the project was postponed.',
        'The workers chose not to come. The contractor closed the batch.',
    ];

    /** Why an approver returned a batch for correction. */
    private const RETURN_REASONS = [
        "The sender's IC copy is missing.",
        'The official receipt does not match the levy for the number of workers.',
        'Two passport copies are not clear. Ask the contractor for new copies.',
        'The quota approval letter copy is not attached.',
    ];

    /** What an approver sometimes notes when approving. */
    private const STEP_COMMENTS = [
        'hou_verified' => ['Checked against the quota approval letter.'],
        'finance_verified' => ['Payment received.', 'Official receipt checked.'],
    ];

    /**
     * Notes staff kept on a batch, [remarks, action when done]; a batch gets one once it is at least this far
     * (RANK).
     */
    private const BATCH_NOTES = [
        0 => [['Contractor to bring the original official receipt.', 'Original receipt received at the counter.']],
        2 => [['Call the contractor to confirm the workers are still coming.', 'Confirmed by phone with the PIC.']],
        3 => [['Contractor asking for the expected arrival date.', 'Gave the date from the agency. Contractor told by email.']],
        4 => [['Arrange the FOMEMA medical check-up for the workers who arrived.', 'Appointments booked at the clinic.']],
        5 => [['2 worker cards not handed over yet.', 'Handed over to the contractor\'s PIC.']],
    ];

    private const WORKORDER_NOTES = [
        ['Contractor asked whether the quota can be extended.', 'Explained that an extension is applied for with KDN. Form sent by email.'],
        ['The original quota approval letter is not with us yet.', 'Original letter received at the counter.'],
        ['Contractor to confirm the country for the next batch.', 'Confirmed: same country as before.'],
    ];

    /** @var array<string, ?User> Who ticks Received and Processed: the first on each status list. */
    private array $tickers = [];

    /** @var Collection<int, ApprovalFlowStep> The approval steps of a VDR batch, in order, with their approvers. */
    private Collection $approvalSteps;

    /** Anyone on staff, for a status list or an approval step with no one. */
    private ?User $anyStaff = null;

    /** The real time: Carbon's test clock is moved while notifications are sent. */
    private Carbon $now;

    private int $passportNo = 0;

    /** @var array<string, true> Names already given, so few repeat. */
    private array $usedNames = [];

    /** @var list<array{quota: VdrQuota, left: int}> CLAB's quotas and the places each has left as batches go to FWCMS. */
    private array $clabQuotas = [];

    /** @var list<string> Work trade codes from Configuration > Labour > Work trades. */
    private array $tradeCodes = [];

    public function run(): void
    {
        mt_srand(1405);
        $this->now = now();
        $this->tradeCodes = array_keys(OptionLists::codes('work-trades'));
        $requests = ApprovalRequest::where('subject_type', 'vdr_batch')->pluck('id');
        DB::table('notifications')->whereIn('data->approval_request_id', $requests)->delete();
        DB::table('notifications')->where('type', VdrBatchNotice::class)->delete();
        DB::table('approval_request_steps')->where('subject_type', 'vdr_batch')->delete();
        ApprovalRequest::whereKey($requests)->delete();
        // Workers handed over in an earlier run are in Labour: take them out again
        $handedOver = DB::table('vdr_batch_workers')->whereNotNull('worker_id')->pluck('worker_id');
        $contractorIds = Worker::whereKey($handedOver)->distinct()->pluck('contractor_id');
        Worker::whereKey($handedOver)->delete();
        foreach (['vdr_documents', 'vdr_logs', 'vdr_batch_workers', 'vdr_batches', 'vdr_quotas', 'vdr_workorders'] as $table) {
            DB::table($table)->delete();
        }

        $this->anyStaff = User::where('role', User::ROLE_STAFF)->orderBy('id')->first();
        $this->tickers = array_map(fn (string $list) => StatusLists::members($list)->first() ?? $this->anyStaff, ['received' => 'vdr.received', 'processed' => 'vdr.processed']);
        $this->approvalSteps = ApprovalFlow::with('steps')->where('type', 'vdr_batch')->sole()->steps;

        $plans = $this->workorderPlans(Contractor::where('status', 'active')->orderBy('id')->get());
        $this->createClabQuotas($plans);

        // Workorders in the order they came in, so the running numbers follow
        usort($plans, fn (array $a, array $b) => $a['submitted_at'] <=> $b['submitted_at']);
        foreach ($plans as &$plan) {
            $plan['workorder'] = VdrWorkorder::create([
                'contractor_id' => $plan['contractor']->id,
                'worker_type' => $plan['worker_type'],
                'workorder_no' => VdrWorkorder::nextWorkorderNo($plan['submitted_at']),
                'ack_no' => $this->chance(60) ? sprintf('AK/%s/%05d', $plan['submitted_at']->format('y'), mt_rand(1, 99999)) : null,
                'submitted_at' => $plan['submitted_at'],
                'created_by' => $this->pick(self::OFFICERS),
                'created_at' => $plan['submitted_at']->copy()->setTime(mt_rand(8, 16), mt_rand(0, 59)),
            ]);
            $plan['workorder']->quota()->create([
                'approval_no' => sprintf('KDN.IM.S.600-2/2/%d Jld.%d(%d)', mt_rand(1, 9), mt_rand(1, 12), mt_rand(1, 80)),
                'approved_count' => $plan['approved'],
                'approved_at' => $plan['approved_at'],
                'expires_at' => $plan['approved_at']->copy()->addYear(),
            ]);
            $plan['workorder']->act446Quota()->create([
                'approval_no' => sprintf('JTKSM/446/%s/%05d', $plan['approved_at']->format('y'), mt_rand(1000, 99999)),
                'remarks' => $this->pick(self::ACCOMMODATION),
                'approved_count' => $plan['act446'],
                'approved_at' => $plan['approved_at']->copy()->addDays(mt_rand(2, 10)),
                'expires_at' => $plan['approved_at']->copy()->addYear(),
            ]);
            $this->workorderLog($plan['workorder'], $plan['approved'], $plan['act446']);
        }
        unset($plan);

        // Batches across all workorders in date order, so batch numbers run on
        $order = [];
        foreach ($plans as $p => $plan) {
            foreach ($plan['batches'] as $b => $batch) {
                $order[] = [$p, $b, $batch['at']];
            }
        }
        usort($order, fn (array $x, array $y) => [$x[2], $x[0]] <=> [$y[2], $y[0]]);

        foreach ($order as [$p, $b]) {
            $previous = $b > 0 ? $plans[$p]['batches'][$b - 1] : null;
            $plans[$p]['batches'][$b]['model'] = $this->createBatch($plans[$p], $plans[$p]['batches'][$b], $previous);
            $this->history($plans[$p]['batches'][$b]['model'], $plans[$p]['batches'][$b]);
        }

        Carbon::setTestNow();
        // Last, so the rest of the data stays the same with or without them
        $this->documents($plans);

        // Each contractor's worker count, with the workers handed over (or no longer)
        $contractorIds = $contractorIds->merge(collect($plans)->map(fn (array $plan) => $plan['contractor']->id))->unique();
        Contractor::whereKey($contractorIds)->get()->each(fn (Contractor $contractor) => $contractor->update(['workers' => $contractor->workerRecords()->count()]));
    }

    /** Each workorder's documents and required documents ticked off, and each batch's documents. */
    private function documents(array $plans): void
    {
        foreach ($plans as $plan) {
            $this->workorderDocuments($plan['workorder']);
            foreach ($plan['batches'] as $batch) {
                $this->batchDocuments($batch['model']->fresh());
            }
        }
    }

    /**
     * The company's letters come in with the workorder, and staff tick them off; the agreement with CLAB only
     * from a new employer. The newest workorders are still waiting for some.
     */
    private function workorderDocuments(VdrWorkorder $workorder): void
    {
        $at = $workorder->created_at->copy();
        $newEmployer = $this->chance(35);
        $received = [];
        foreach (array_keys(VdrWorkorder::REQUIRED_DOCUMENTS) as $key) {
            if (($key === 'agreement' && ! $newEmployer) || ($at->gt(today()->subDays(7)) && $this->chance(50))) {
                continue;
            }
            $received[$key] = ['on' => $this->past($at->copy()->addDays(mt_rand(0, 3)))->toDateString(), 'by' => $this->pick(self::OFFICERS)];
        }
        $workorder->update(['documents_received' => $received ?: null]);

        $short = str($workorder->contractor->name)->before(' ')->upper();
        $files = [
            ['Surat_Kelulusan_Kuota_KDN.pdf', 'Quota approval letter from KDN', true],
            ['Surat_Kelulusan_446.pdf', 'Act 446 approval', $this->chance(70)],
            ['Surat_Wakil_Syarikat_'.$short.'.pdf', 'Company representative letter, IC copy and KWSP statement', isset($received['company_rep']) && $this->chance(70)],
            ['Perjanjian_CLAB_'.$short.'.pdf', 'Agreement with CLAB, signed (2 sets), with Akujanji Majikan', isset($received['agreement'])],
        ];
        foreach ($files as [$name, $description, $kept]) {
            if ($kept) {
                $this->document($workorder, null, $name, $description, $workorder->created_by, $at->copy()->addDays(mt_rand(0, 3)));
            }
        }
    }

    /** A batch's documents: biodata and the receipt when registered, then the e-visa note, insurance, medical, handover and permits. */
    private function batchDocuments(VdrBatch $batch): void
    {
        $officer = $batch->attending_officer;
        $no = $batch->batch_no;
        $registered = $batch->created_at->copy();
        $workers = $batch->workers()->pluck('name');
        $later = fn (?CarbonInterface $date) => $date ? Carbon::parse($date)->setTime(mt_rand(9, 16), mt_rand(0, 59)) : null;

        foreach ($workers as $name) {
            if ($this->chance(40)) {
                $this->document($batch->workorder, $batch, str($name)->upper()->replace(' ', '_').'_BIODATA.pdf', 'Biodata', $officer, $registered);
            }
        }
        if ($batch->receipt_no) {
            $this->document($batch->workorder, $batch, $batch->receipt_no.'.pdf', 'Official receipt for the levy', $officer, $registered);
        }
        if ($this->chance(30)) {
            $this->document($batch->workorder, $batch, 'AKU_JANJI_MAJIKAN_BATCH_'.$no.'.pdf', 'Akujanji Majikan', $officer, $registered);
        }

        $stages = [
            [$batch->rejected_at, 'FWCMS_Rejection_BATCH_'.$no.'.pdf', 'Rejection notice from FWCMS', true],
            [$batch->visa_approved_at, 'Evisa-Note-BATCH_'.$no.'_('.$workers->count().'_PAX).pdf', 'E-visa note', true],
            [$batch->visa_approved_at, 'Insurans_BATCH_'.$no.'.pdf', 'Insurance purchase', $this->chance(60)],
            [$batch->arrived_at, 'FOMEMA_BATCH_'.$no.'.pdf', 'Medical check-up (FOMEMA) results', $this->chance(50)],
            [$batch->handed_over_at, 'Handover_Acknowledgement_BATCH_'.$no.'.pdf', 'Handover letter, signed by the contractor', true],
            [$batch->completed_at, 'PLKS_BATCH_'.$no.'.pdf', 'Work permits (PLKS)', $this->chance(60)],
        ];
        foreach ($stages as [$date, $name, $description, $kept]) {
            if ($date && $kept) {
                $this->document($batch->workorder, $batch, $name, $description, $officer, $later($date));
            }
        }
    }

    /** A sample document (no file behind it) kept on a workorder, or on one of its batches. */
    private function document(VdrWorkorder $workorder, ?VdrBatch $batch, string $name, string $description, ?string $by, CarbonInterface $at): void
    {
        VdrDocument::create([
            'vdr_workorder_id' => $workorder->id,
            'vdr_batch_id' => $batch?->id,
            'file_name' => $name,
            'description' => $description,
            'size' => mt_rand(90, 2400) * 1024,
            'path' => null,
            'uploaded_by' => $by ?? $this->pick(self::OFFICERS),
            'uploaded_at' => $this->past(Carbon::parse($at)->addMinutes(mt_rand(10, 240))),
        ]);
    }

    /** CLAB's own quotas (CLAB_QUOTAS), valid for a year from approval. */
    private function createClabQuotas(array $plans): void
    {
        $byCase = collect($plans)->keyBy('case');
        foreach (self::CLAB_QUOTAS as $i => [$daysAgo, $count, $type, $for, $remarks]) {
            $approvedAt = today()->subDays($daysAgo);
            $caseToCase = $type === 'case_to_case';
            $this->addClabQuota([
                'approval_no' => sprintf('KDN/%05d/QB%s%06d', 21000 + $i * 37, $approvedAt->format('y'), mt_rand(100000, 999999)),
                'remarks' => $remarks,
                'type' => $type,
                'contractor_id' => $caseToCase ? $byCase[$for]['contractor']->id : null,
                'country' => $caseToCase ? null : $for,
                'approved_count' => $count,
                'approved_at' => $approvedAt,
                'expires_at' => $approvedAt->copy()->addYear(),
            ]);
        }
    }

    private function addClabQuota(array $values): VdrQuota
    {
        $quota = VdrQuota::create(['kind' => 'clab', 'created_at' => Carbon::parse($values['approved_at'])->addDays(2)->setTime(10, 0)] + $values);
        $this->clabQuotas[] = ['quota' => $quota, 'left' => $quota->approved_count];

        return $quota;
    }

    /**
     * The CLAB quota a batch went to FWCMS under on $on: valid then, with room for all its workers; a case-to-case
     * quota for its contractor first, then one for its country, then any, expiring soonest. If none has room, CLAB
     * applied for another general quota a few weeks before.
     */
    private function clabQuotaFor(VdrBatch $batch, CarbonInterface $on, int $size): VdrQuota
    {
        $contractorId = $batch->workorder->contractor_id;
        $fits = collect($this->clabQuotas)
            ->filter(fn (array $entry) => $entry['left'] >= $size
                && $entry['quota']->approved_at->lte($on) && $entry['quota']->expires_at->copy()->endOfDay()->gte($on)
                && ($entry['quota']->type === 'case_to_case'
                    ? $entry['quota']->contractor_id === $contractorId
                    : in_array($entry['quota']->country, [null, $batch->country], true)))
            ->sortBy(fn (array $entry) => [$entry['quota']->type === 'case_to_case' ? 0 : 1, $entry['quota']->country ? 0 : 1, $entry['quota']->expires_at->toDateString()]);

        $key = $fits->keys()->first();
        if ($key === null) {
            $approvedAt = Carbon::parse($on)->subDays(mt_rand(20, 40))->startOfDay();
            $this->addClabQuota([
                'approval_no' => sprintf('KDN/%05d/QB%s%06d', mt_rand(22000, 29999), $approvedAt->format('y'), mt_rand(100000, 999999)),
                'remarks' => 'Additional quota.', 'type' => 'clab', 'approved_count' => 150,
                'approved_at' => $approvedAt, 'expires_at' => $approvedAt->copy()->addYear(),
            ]);
            $key = array_key_last($this->clabQuotas);
        }
        $this->clabQuotas[$key]['left'] -= $size;

        return $this->clabQuotas[$key]['quota'];
    }

    /**
     * What to create: each workorder's dates, quota and batches.
     *
     * @return list<array<string, mixed>>
     */
    private function workorderPlans(Collection $contractors): array
    {
        $contractors = $contractors->all();
        shuffle($contractors); // follows mt_srand, so every run gives the same data
        $plans = [];

        foreach ($contractors as $i => $contractor) {
            $plans[] = $this->plan($contractor, $i);
            if ($i < 4) {
                $plans[] = $this->plan($contractor, 100 + $i); // an older, second workorder
            }
        }

        return $plans;
    }

    /** One workorder's plan. $case picks the set cases (0 to 3); a $case of 100 or more is an older workorder. */
    private function plan(Contractor $contractor, int $case): array
    {
        $daysAgo = match (true) {
            $case === 0 => 132,
            $case === 1 => 455,
            $case === 2 => 300,
            $case === 3 => 2,
            isset(self::RECENT_CASES[$case]) => mt_rand(60, 200),
            $case >= 100 => mt_rand(330, 470),
            default => $this->chance(50) ? mt_rand(4, 130) : mt_rand(131, 420),
        };
        $submitted = today()->subDays($daysAgo);
        $approvedAt = match ($case) {
            1 => $submitted->copy()->subDays(40),                // expired about 3 months ago
            2 => today()->subYear()->addDays(34),                // expires in 34 days
            default => $submitted->copy()->subDays(mt_rand(14, 75)),
        };
        $approved = match (true) {
            $case === 0 => 5,
            in_array($case, [1, 2], true) => 20,
            isset(self::RECENT_CASES[$case]) => max(12, $this->pick(self::QUOTA_SIZES)),
            default => $this->pick(self::QUOTA_SIZES),
        };
        $country = $this->weightedCountry();

        // About one workorder in four is for Outsource workers; picked by case, so the random data stays the same
        $workerType = $case % 4 === 2 ? 'outsource' : 'normal';

        $plan = ['case' => $case, 'contractor' => $contractor, 'worker_type' => $workerType, 'submitted_at' => $submitted, 'approved_at' => $approvedAt, 'approved' => $approved, 'country' => $country];

        $recent = self::RECENT_CASES[$case] ?? null;
        $plan['batches'] = match ($case) {
            // The legacy example: 2 then 3 of a quota of 5
            0 => [
                $this->batchPlan($submitted, 2, $country, 'handed_over'),
                $this->batchPlan($submitted->copy()->addDays(90), 3, $country, 'visa_approved'),
            ],
            1 => [$this->batchPlan($submitted, 6, $country, 'completed'), $this->batchPlan($submitted->copy()->addDays(110), 5, $country, 'completed')],
            2 => [$this->batchPlan($submitted, 8, $country, 'completed')],
            3 => [$this->batchPlan($submitted, 4, $country, 'draft')],
            default => $recent ? [
                $this->batchPlan($submitted, mt_rand(2, 4), $country),
                $this->batchPlan(today()->subDays($recent['days']), mt_rand(2, 5), $country, $recent['status'] ?? null, $recent['stop'] ?? null),
            ] : $this->batchPlans($plan),
        };

        // The Act 446 approval: usually for as many workers, now and then fewer (but enough for its batches)
        $applied = array_sum(array_column($plan['batches'], 'size'));
        $plan['act446'] = $applied < $approved && $this->chance(15) ? mt_rand(max(1, $applied), $approved - 1) : $approved;

        return $plan;
    }

    /** Batches for an ordinary workorder: one every one to three months while the quota lasts. */
    private function batchPlans(array $plan): array
    {
        $end = min(today(), $plan['approved_at']->copy()->addYear()->subDay());
        if ($plan['submitted_at']->diffInDays(today()) < 10 && $this->chance(35)) {
            return []; // just opened: no batch yet
        }

        // Older workorders have used more of their quota
        $share = $plan['submitted_at']->diffInDays(today()) > 200 ? mt_rand(60, 100) : mt_rand(30, 85);
        $left = max(1, (int) round($plan['approved'] * $share / 100));
        $batches = [];
        $at = $plan['submitted_at']->copy();
        $country = $plan['country'];

        while ($left > 0 && $at->lte($end) && count($batches) < 4) {
            $size = mt_rand(min(2, $left), min(10, $left));
            $batchCountry = $this->chance(12) ? $this->weightedCountry() : $country;
            $batches[] = $this->batchPlan($at->copy(), $size, $batchCountry);
            $left -= $size;
            $at->addDays(mt_rand(25, 90));
        }

        return $batches;
    }

    /**
     * A batch registered on $at with $size workers. Its stage follows its age unless given. $stop: where it stops
     * before it is approved, ['wait', status or step] or ['return', step].
     */
    private function batchPlan(CarbonInterface $at, int $size, string $country, ?string $status = null, ?array $stop = null): array
    {
        $age = (int) $at->diffInDays(today());
        if ($stop) {
            $status = $stop[0] === 'wait' ? 'in_approval' : 'returned';
        }
        $status ??= match (true) {
            $age > 60 && $this->chance(3) => 'closed',
            $age > 20 && $this->chance(4) => 'rejected',
            $age >= 120 => 'completed',
            $age >= 70 => $this->chance(60) ? 'handed_over' : 'completed',
            $age >= 40 => 'arrived',
            $age >= 22 => 'visa_approved',
            $age >= 12 => 'submitted',
            $age >= 9 => 'approved',
            $age >= 3 => $this->chance(25) ? 'returned' : 'in_approval',
            default => 'draft',
        };
        // Returned for correction by an approver: a draft again
        $returned = $status === 'returned';
        $status = $returned ? 'draft' : $status;

        // Arrived or further: about one in fourteen did not turn up
        $ptm = 0;
        if (self::RANK[$status] >= 4) {
            for ($i = 0; $i < $size; $i++) {
                $ptm += $this->chance(7) ? 1 : 0;
            }
        }

        return [
            'at' => $at, 'size' => $size, 'country' => $country, 'status' => $status, 'ptm' => min($ptm, $size - 1),
            'returned' => $returned,
            'stop' => $stop,
            // Went through, but was returned for correction once on the way
            'retry' => $age >= 25 && ! in_array($status, ['draft', 'in_approval'], true) && $this->chance(12),
        ];
    }

    private function createBatch(array $plan, array $batch, ?array $previous): VdrBatch
    {
        $contractor = $plan['contractor'];
        $rank = self::RANK[$batch['status']];
        $branch = $this->pick(['KL', 'KL', 'KL', 'KL', 'KL', 'JB', 'JB', 'PG', 'PG', 'KTN']);
        // A batch after one with workers who did not turn up replaces them
        $replaces = $previous && $previous['ptm'] > 0 ? $previous : null;

        $model = $plan['workorder']->batches()->create([
            'batch_no' => VdrBatch::nextBatchNo(),
            'status' => $batch['status'],
            'country' => $batch['country'],
            'branch' => $branch,
            'submitted_at' => $batch['at'],
            'receipt_no' => $rank > 0 || $this->chance(50) ? sprintf('OR%06d-KL', mt_rand(100000, 199999)) : null,
            // Whoever keyed it in at the counter; its person in charge is whoever processes it (round)
            'attending_officer' => $this->pick(self::OFFICERS),
            'sender_name' => $contractor->pic_name,
            'sender_ic_no' => $this->chance(55) ? sprintf('%02d%02d%02d-%02d-%04d', mt_rand(60, 95), mt_rand(1, 12), mt_rand(1, 28), $this->pick([1, 8, 10, 14]), mt_rand(1000, 9999)) : null,
            'sender_phone' => PhoneNumber::international($contractor->phone),
            'sender_email' => $this->chance(70) ? $contractor->email : null,
            'is_replacement' => (bool) $replaces,
            'replacement_at' => $replaces ? $batch['at'] : null,
            'replacement_reason' => $replaces
                ? 'Replacing '.$replaces['ptm'].' '.str('worker')->plural($replaces['ptm']).' who did not turn up in batch '.$replaces['model']->batch_no.'.'
                : null,
            'closed_at' => $batch['status'] === 'closed' ? $batch['at']->copy()->addDays(mt_rand(20, 50)) : null,
            'close_reason' => $batch['status'] === 'closed' ? $this->pick(self::CLOSE_REASONS) : null,
            'created_at' => $batch['at']->copy()->setTime(mt_rand(8, 16), mt_rand(0, 59)),
        ]);

        $ptmLeft = $batch['ptm'];

        for ($i = 0; $i < $batch['size']; $i++) {
            $ptm = $rank >= 4 && $ptmLeft > 0 && ($ptmLeft >= $batch['size'] - $i || $this->chance(30));
            $ptmLeft -= $ptm ? 1 : 0;

            $model->workers()->create([
                ...$this->biodata($batch['country'], $plan['workorder']->isOutsource(), $batch['at']),
                'fwcms_ref' => $rank >= 2 ? sprintf('BPA/FWCMS/RDAW%010d', mt_rand(1000000000, 1999999999)) : null,
                'cv_receipt_no' => $rank >= 3 ? sprintf('%s%07dG', $batch['at']->format('y'), mt_rand(1000000, 9999999)) : null,
                'entry_date' => $rank >= 4 && ! $ptm ? min(today()->subDay(), $batch['at']->copy()->addDays(mt_rand(24, 38))) : null,
                'is_ptm' => $ptm,
            ]);
        }

        return $model;
    }

    /** The workorder's own log: when it was opened, and now and then a note. */
    private function workorderLog(VdrWorkorder $workorder, int $approved, int $act446): void
    {
        $this->log($workorder, $workorder->created_at, 'Workorder created for '.mb_strtolower($workorder->workerTypeLabel()).' workers, with a quota of '.$approved.' '.str('worker')->plural($approved).'.'
            .($act446 < $approved ? " The Act 446 approval allows {$act446}." : ''), $workorder->created_by);

        if ($this->chance(30)) {
            [$remarks, $action] = $this->pick(self::WORKORDER_NOTES);
            $this->note($workorder, $workorder->created_at->copy()->addDays(mt_rand(1, 20))->setTime(mt_rand(9, 16), mt_rand(0, 59)), $remarks, $action);
        }
    }

    /**
     * What happened to a batch: registered, received, processed, each approval step (with a return now and then), and
     * what came after. Recent ones also send the notices they would have sent, read once someone acted.
     */
    private function history(VdrBatch $batch, array $plan): void
    {
        $names = $batch->workers()->pluck('name');
        $at = $batch->created_at->copy();
        $this->log($batch, $at, 'Batch registered as a draft.', $batch->attending_officer);
        $this->log($batch, $at, 'Added '.$names->count().' '.str('worker')->plural($names->count()).': '.$names->join(', ').'.', $batch->attending_officer);
        $this->log($batch->workorder, $at, "Batch {$batch->batch_no} registered, for workers from {$batch->country}.", $batch->attending_officer);

        $rank = self::RANK[$plan['status']];
        if ($plan['status'] !== 'draft' || $plan['returned']) {
            $round = 0;
            if ($plan['retry']) {
                [$at] = $this->round($batch, ++$round, $this->later($at), $this->returnAt());
                $at->addDays(mt_rand(1, 3))->setTime(mt_rand(9, 16), mt_rand(0, 59));
            }

            // The last time: returned, waiting for a tick or at a step, or approved
            $stop = $plan['stop'] ?? match (true) {
                $plan['returned'] => $this->returnAt(),
                $plan['status'] === 'in_approval' => ['wait', $this->pick(['received', 'processed', 'hou_verified', 'finance_verified', 'ceo_approved'])],
                default => null,
            };
            [$at, $status] = $this->round($batch, ++$round, $this->later($at), $stop);

            if ($status === 'approved') {
                // As planned: one returned on the way was a draft again meanwhile
                $batch->update(['status' => $plan['status']]);
                $this->afterApproval($batch, $plan, $at);
            } else {
                // One that ran into today is still waiting, whatever the plan said
                $batch->update(['status' => $status]);
            }
        }

        // A note now and then, done unless it is recent
        $notes = collect(self::BATCH_NOTES)->filter(fn (array $notes, int $from) => $from <= $rank)->flatten(1)->all();
        if ($notes && $this->chance(30)) {
            [$remarks, $action] = $this->pick($notes);
            $this->note($batch, $batch->created_at->copy()->addDays(mt_rand(1, max(1, (int) $batch->created_at->diffInDays($this->now) - 1)))->setTime(mt_rand(9, 16), mt_rand(0, 59)), $remarks, $action);
        }
    }

    /** Where a returned round stops: ['return', step], mostly at the first step. */
    private function returnAt(): array
    {
        return ['return', $this->pick(['hou_verified', 'hou_verified', 'hou_verified', 'finance_verified', 'ceo_approved'])];
    }

    /**
     * One time through a batch's approval from $at: Received and Processed ticked, then each approval step, all the way
     * or until $stop (['wait', status or step] or ['return', step]). Each takes a few office hours; what runs into the
     * present waits.
     *
     * @return array{0: Carbon, 1: string} when it ended, and the batch's status then
     */
    private function round(VdrBatch $batch, int $round, Carbon $at, ?array $stop): array
    {
        $waits = fn (string $step, Carbon $next): bool => $stop === ['wait', $step] || $next->gt($this->now->copy()->subHour());

        $received = $this->later($at);
        if ($waits('received', $received)) {
            return [$at, 'draft'];
        }
        $by = $this->tickers['received'];
        $batch->update(['received_at' => $received, 'received_by_id' => $by->id, 'received_by' => $by->name]);
        $this->log($batch, $received, 'Received by Operation.', $by->name);
        $this->readNotices($batch, $received);
        $this->sendNotice($batch, 'vdr.processed', $received, "Batch {$batch->batch_no} is waiting for you: Processed by Operation Assistant",
            $batch->summaryLine()." Received by {$by->name}.", 'amber', $by);

        $at = $this->later($received);
        if ($waits('processed', $at)) {
            return [$received, 'received'];
        }
        $sender = $this->tickers['processed'];
        $batch->update(['processed_at' => $at, 'processed_by_id' => $sender->id, 'processed_by' => $sender->name, 'person_in_charge' => $sender->name]);
        $this->log($batch, $at, 'Processed by Operation Assistant. Sent for approval'.($round > 1 ? " again (round {$round})." : '.'), $sender->name);
        $this->readNotices($batch, $at);
        $request = $this->request($batch, $sender, $round, $at);

        foreach ($request->steps as $step) {
            $key = $step->flowStep->legacy_key;
            $approver = $step->flowStep->approver ?? $this->anyStaff;
            $step->update(['reached_at' => $at]);
            $this->tell($approver, new ApprovalRequested($request, $step), $at);

            $next = $this->later($at);
            if ($waits($key, $next)) {
                return [$at, 'in_approval'];
            }
            $at = $next;
            $returns = $stop === ['return', $key];
            $note = match (true) {
                $returns => $this->pick(self::RETURN_REASONS),
                isset(self::STEP_COMMENTS[$key]) && $this->chance(35) => $this->pick(self::STEP_COMMENTS[$key]),
                default => null,
            };
            $step->update(['outcome' => $returns ? 'returned' : 'approved', 'decided_by_id' => $approver->id, 'decided_by_name' => $approver->name, 'capacity' => 'approver', 'note' => $note, 'decided_at' => $at]);
            $this->log($batch, $at, $step->decisionLabel().($note ? ($returns ? ': ' : '. ').$note : '.'), $approver->name);
            DB::table('notifications')->where('data->approval_request_id', $request->id)->whereNull('read_at')->update(['read_at' => $at]);

            if ($returns) {
                $this->decided($request, 'returned', $approver, $note, $at);
                $batch->backToDraft();
                $this->sendNotice($batch, 'vdr.received', $at, "Batch {$batch->batch_no} returned for correction",
                    str("Returned by {$approver->name}: {$note}")->finish('.').' It is a draft again: '.$batch->howToSendAgain().'.', 'red', $sender, readAfterDays: 4);

                return [$at, 'draft'];
            }
        }

        $this->decided($request, 'approved', $approver, $note, $at);
        $this->sendNotice($batch, 'vdr.received', $at, "Batch {$batch->batch_no} approved", $batch->summaryLine().' Next: submit it to FWCMS.', 'green', $sender, readAfterDays: 2);

        return [$at, 'approved'];
    }

    /**
     * Events after it was approved: FWCMS under a CLAB quota, the Calling Visa, arrival, handover (the workers
     * who came join Labour), JIM with the PLKS and green cards, or how it ended. Each also fills in the batch's date for it.
     */
    private function afterApproval(VdrBatch $batch, array $plan, Carbon $approvedAt): void
    {
        $rank = self::RANK[$plan['status']];
        if ($rank < 2) {
            return;
        }
        $officer = $batch->attending_officer;
        $submitted = $approvedAt->copy()->addDays(mt_rand(1, 3))->setTime(mt_rand(9, 16), mt_rand(0, 59));
        $quota = $this->clabQuotaFor($batch, $submitted, $plan['size']);
        $batch->workers()->update(['quota_approval_no' => $quota->approval_no]);
        $batch->update(['clab_quota_id' => $quota->id, 'fwcms_submitted_at' => $submitted->toDateString()]);
        $this->log($batch, $submitted, "Submitted to FWCMS under CLAB quota {$quota->approval_no}.", $officer);

        if ($plan['status'] === 'rejected') {
            $reason = "The workers' biodata did not match the agency's records.";
            $rejected = $this->past($submitted->copy()->addDays(mt_rand(6, 14)));
            $batch->update(['rejected_at' => $rejected->toDateString(), 'reject_reason' => $reason]);
            $this->log($batch, $rejected, 'Rejected by FWCMS: '.$reason, $officer);

            return;
        }
        $arrived = $batch->workers()->whereNotNull('entry_date')->min('entry_date');
        if ($rank >= 3) {
            // A week or two after FWCMS, and before the workers arrive or the batch is closed
            $visa = $submitted->copy()->addDays(mt_rand(8, 14));
            $before = collect([$arrived ? Carbon::parse($arrived)->subDays(3) : null, $batch->closed_at?->copy()->subDays(2)])->filter()->min();
            if ($before && $visa->gt($before)) {
                $visa = $before->max($submitted->copy()->addDays(2));
            }
            $visa = $this->past($visa->setTime(mt_rand(9, 16), mt_rand(0, 59)));
            $batch->update(['visa_approved_at' => $visa->toDateString()]);
            // The Calling Visa fee is paid just before it is issued; the visa is valid for three months
            $batch->workers()->update([
                'cv_fee_paid_at' => $visa->copy()->subDays(mt_rand(1, 3))->max($submitted)->toDateString(),
                'cv_expires_at' => $visa->copy()->addMonths(3)->subDay()->toDateString(),
            ]);
            $this->log($batch, $visa, $batch->workorder->isOutsource() ? 'Visa approved. eVisas printed.' : 'Calling Visa approved.', $officer);
        }
        $this->visaDates($batch, $rank);
        if ($plan['status'] === 'closed') {
            $this->log($batch, $batch->closed_at->copy()->setTime(mt_rand(9, 16), mt_rand(0, 59)), 'Batch closed: '.$batch->close_reason, $officer);

            return;
        }
        if ($rank < 4 || ! $arrived) {
            return;
        }

        $arrivedAt = Carbon::parse($arrived)->setTime(mt_rand(9, 16), mt_rand(0, 59));
        $came = $plan['size'] - $plan['ptm'];
        $batch->update(['arrived_at' => $arrivedAt->toDateString()]);
        // They come over a few days, the last of them before the handover (a week after the first at the soonest)
        $lastDay = $arrivedAt->copy()->addDays(6)->toDateString();
        $batch->workers()->whereDate('entry_date', '>', $lastDay)->update(['entry_date' => $lastDay]);
        $batch->workers()->where('is_ptm', true)->update(['ptm_at' => $arrivedAt->toDateString()]);
        // One batch in three still waits for its last worker (picked by number)
        $late = $rank === 4 && $came >= 3 && $batch->batch_no % 3 === 0;
        if ($late) {
            $batch->workers()->whereNotNull('entry_date')->reorder('entry_date', 'desc')->orderByDesc('id')->first()->update(['entry_date' => null]);
            $came--;
        }
        $this->arrivals($batch, $arrivedAt, $officer);
        $outsource = $batch->workorder->isOutsource();
        if ($rank < 5) {
            // Half the outsource batches waiting for their handover already have their contract (picked by number)
            if ($outsource && $batch->batch_no % 2 === 0) {
                $this->contract($batch, $this->past($arrivedAt->copy()->addDays(2)), $officer);
            }

            return;
        }

        $handedOver = $this->past($arrivedAt->copy()->addDays(mt_rand(7, 14))->setTime(mt_rand(9, 16), mt_rand(0, 59)));
        $permitsAt = $rank >= 6 ? $this->past($arrivedAt->copy()->addDays(mt_rand(30, 60))->setTime(mt_rand(9, 16), mt_rand(0, 59)))->max($handedOver->copy()->addDay()) : null;
        // Outsource: the contract a couple of days before the handover, its year from the handover date
        $contractEnd = $outsource ? OutsourceContract::end($handedOver->copy()->startOfDay()) : null;
        if ($outsource) {
            $this->contract($batch, $handedOver->copy()->subDays(2)->max($arrivedAt->copy()->addHour()), $officer, $handedOver->copy()->startOfDay());
        }
        $this->joinLabour($batch, $handedOver, $permitsAt, $contractEnd);
        $batch->update(['handed_over_at' => $handedOver->toDateString()]);
        $this->log($batch, $handedOver, "Handed over to the contractor: {$came} ".str('worker')->plural($came).' added to Labour.'
            .($contractEnd ? " On contract for one year, due back with CLAB by {$contractEnd->format('d M Y')}." : ''), $officer);
        $this->firstPermits($batch, $handedOver, $permitsAt, $officer);
    }

    /**
     * After the handover: submitted to JIM a week later, the PLKS back on $permitsAt, or 17 days later in a batch still
     * open, and the green cards processed 4 days after it and received 10 days after that, as in legacy. How far an open
     * batch is goes by its number, not drawn, so the rest of the demo data stays the same: one in four is still to be
     * submitted, one is with JIM, one has its PLKS, and one its green cards processed.
     */
    private function firstPermits(VdrBatch $batch, Carbon $handedOver, ?Carbon $permitsAt, string $officer): void
    {
        $workers = $batch->workers()->whereNotNull('worker_id')->with('labourWorker')->get();
        $for = ' for '.$workers->count().' '.str('worker')->plural($workers->count());
        $steps = $permitsAt ? 5 : $batch->batch_no % 4;
        $submitted = $handedOver->copy()->addDays(7)->min($permitsAt?->copy()->subDay() ?? $handedOver->copy()->addDays(7));
        $permitsAt ??= $submitted->copy()->addDays(17);
        $processed = $permitsAt->copy()->addDays(4);
        $received = $processed->copy()->addDays(10);
        if ($steps === 5) {
            [$processed, $received] = [$this->past($processed)->max($permitsAt), $this->past($received)->max($permitsAt)];
        }
        $invoice = sprintf('PFHQP1%s%06d', $processed->format('ym'), 30000 + $batch->batch_no);

        foreach ([
            [1, $submitted, 'jim_submitted', ['jim_submitted_at' => $submitted->toDateString()], "Submitted to JIM on {$submitted->format('d M Y')}{$for}."],
            // Its PLKS was paid the day after it was submitted
            [2, $permitsAt, 'jim_received', ['plks_paid_at' => $submitted->copy()->addDay()->min($permitsAt)->toDateString(), 'plks_printed_at' => $permitsAt->toDateString()], "PLKS received from JIM{$for}."],
            [3, $processed, 'jim_received', ['green_card_processed_at' => $processed->toDateString(), 'proforma_invoice' => $invoice], "Green cards processed on proforma invoice {$invoice}{$for}."],
            [5, $received, 'completed', ['green_card_received_at' => $received->toDateString()], "Green cards received{$for}. Batch completed."],
        ] as [$step, $at, $status, $dates, $event]) {
            if ($steps < $step || $at->isFuture()) {
                return;
            }
            $batch->workers()->whereNotNull('worker_id')->update($dates);
            $batch->update(['status' => $status] + ($status === 'completed' ? ['completed_at' => $at->toDateString()] : []));
            $this->log($batch, $at, $event, $officer);
            if ($step === 2) {
                $workers->filter(fn (VdrBatchWorker $worker) => $worker->labourWorker->permit_no === null)->each(fn (VdrBatchWorker $worker) => $worker->labourWorker->update([
                    'permit_no' => sprintf('EP%06d%09dC%02d', $batch->batch_no, $worker->id, $worker->id % 100), 'permit_expires_at' => $permitsAt->copy()->addYear()->subDay()->toDateString(),
                ]));
            }
        }
    }

    /** A line in the log for each date its workers came, those who did not turn up (PTM) said on the first. */
    private function arrivals(VdrBatch $batch, Carbon $firstAt, string $by): void
    {
        $workers = $batch->workers()->get();
        $ptm = $workers->where('is_ptm', true)->count();
        $came = 0;
        foreach ($workers->whereNotNull('entry_date')->countBy(fn (VdrBatchWorker $worker) => $worker->entry_date->toDateString())->sortKeys() as $date => $count) {
            $came += $count;
            $left = $workers->count() - $ptm - $came;
            $this->log($batch, $firstAt->copy()->setDateFrom(Carbon::parse($date)), $count.' '.str('worker')->plural($count).' arrived on '.Carbon::parse($date)->format('d M Y').": {$came} of {$workers->count()}"
                .($left ? ' so far' : '').($ptm ? ", {$ptm} did not turn up (PTM)" : '').($left ? ", {$left} still to arrive." : '.'), $by);
        }
    }

    /**
     * When each worker's Calling Visa was printed (within days of its approval; a few of a batch still waiting for its
     * arrival are not yet) and when their eVisa was submitted and printed. Worked out from the worker's ID, not drawn, so
     * the rest of the demo data stays the same. Outsource workers have only an eVisa, which every one who came has.
     */
    private function visaDates(VdrBatch $batch, int $rank): void
    {
        $outsource = $batch->workorder->isOutsource();
        foreach ($batch->workers()->get() as $worker) {
            $turn = $worker->id % 7;
            if ($outsource) {
                $printed = $rank >= 3 && ! ($batch->status === 'visa_approved' && $turn === 0) ? $batch->visa_approved_at->copy()->addDays($rank === 3 ? $turn % 3 : 0)->min(today()) : null;
                $worker->update([
                    'cv_receipt_no' => null, 'cv_fee_paid_at' => null, 'cv_expires_at' => null,
                    'evisa_submitted_at' => ($printed ?? $batch->fwcms_submitted_at)->copy()->subDays($printed ? 3 : 0)->max($batch->fwcms_submitted_at)->toDateString(),
                    'evisa_printed_at' => $printed?->toDateString(),
                ]);

                continue;
            }
            $cv = $rank >= 3 ? $batch->visa_approved_at->copy()->addDays($rank === 3 ? $turn % 3 : 0) : null;
            if ($rank === 3 && $batch->status === 'visa_approved' && $turn === 0) {
                $worker->cv_receipt_no = null;
                $cv = null;
            }
            $submitted = ($cv ?? $batch->fwcms_submitted_at)->copy()->addDays($turn % 3);
            $printed = $submitted->copy()->addDays(3 + $turn);
            $before = $worker->entry_date ?? $batch->closed_at ?? today()->addDay();
            $worker->update([
                'cv_printed_at' => $cv?->min(today())->toDateString(),
                'evisa_submitted_at' => $submitted->lt($before) && $turn !== 5 ? $submitted->toDateString() : null,
                'evisa_printed_at' => $rank >= 3 && $printed->lt($before) && $turn !== 5 ? $printed->toDateString() : null,
            ]);
        }
    }

    /**
     * The contract of an outsource batch's workers who came, generated at $at by $by and planned to start on $startsOn
     * (three days on if not given). The handover date sets the final dates, so those handed over are given theirs.
     */
    private function contract(VdrBatch $batch, Carbon $at, string $by, ?Carbon $startsOn = null): void
    {
        $startsOn ??= $at->copy()->addDays(3)->startOfDay();
        $batch->workers()->whereNotNull('entry_date')->update([
            'contract_months' => OutsourceContract::MONTHS,
            'contract_starts_at' => $startsOn->toDateString(),
            'contract_generated_at' => $at,
            'contract_generated_by' => $by,
        ]);
        $this->log($batch, $at, "Contract generated: one year with {$batch->workorder->contractor->name}, planned from {$startsOn->format('d M Y')}.", $by);
    }

    /**
     * The workers who came, handed over to the contractor on $handedOver: each joins Labour as the workorder's type of
     * worker, employed by the contractor from that day, with their PLKS (valid a year) once it was issued on $permitsIssued.
     * Outsourced workers are on the batch's contract until $contractEnd.
     */
    private function joinLabour(VdrBatch $batch, Carbon $handedOver, ?Carbon $permitsIssued, ?Carbon $contractEnd = null): void
    {
        $contractorId = $batch->workorder->contractor_id;
        foreach ($batch->workers()->with('batch')->where('is_ptm', false)->get() as $worker) {
            $labour = Worker::create($worker->labourAttributes() + [
                'contractor_id' => $contractorId,
                'type' => $batch->workorder->worker_type,
                'status' => 'active',
                'substatus' => 'Hired',
                'contract_expires_at' => $contractEnd?->toDateString(),
                'permit_no' => $permitsIssued ? sprintf('EP%06d%09d%s%02d', mt_rand(0, 999999), mt_rand(0, 999999999), chr(mt_rand(65, 90)), mt_rand(0, 99)) : null,
                'permit_expires_at' => $permitsIssued?->copy()->addYear()->subDay()->toDateString(),
                'created_at' => $handedOver,
                'updated_at' => $permitsIssued ?? $handedOver,
            ]);
            $labour->setTrades($worker->labourTrades());
            $labour->employments()->create(['contractor_id' => $contractorId, 'started_at' => $handedOver->toDateString(), 'created_at' => $handedOver]);
            $worker->update(['worker_id' => $labour->id, 'handed_over_at' => $handedOver->toDateString()]);
        }
    }

    /** The request of a batch's round, sent by $by (who processed it), with the steps of its setup, none reached yet. */
    private function request(VdrBatch $batch, User $by, int $round, Carbon $sentAt): ApprovalRequest
    {
        $request = ApprovalRequest::create([
            'subject_type' => $batch->getMorphClass(), 'subject_id' => $batch->id, 'flow_type' => $batch->approvalFlowType(), 'round' => $round,
            'requested_by' => $by->id, 'requested_by_name' => $by->name, 'requested_at' => $sentAt, 'status' => 'pending',
        ]);
        foreach ($this->approvalSteps as $i => $step) {
            $request->steps()->create([
                'subject_type' => $request->subject_type, 'subject_id' => $request->subject_id, 'round' => $round,
                'approval_flow_step_id' => $step->id, 'sort' => $i + 1, 'name' => $step->name,
            ]);
        }

        return $request->load('steps.flowStep.approver');
    }

    /** The request ends at $at, decided at its last step by $by, and whoever sent it is told. */
    private function decided(ApprovalRequest $request, string $status, User $by, ?string $note, Carbon $at): void
    {
        $request->update(['status' => $status, 'decided_by' => $by->id, 'decided_by_name' => $by->name, 'decided_at' => $at, 'decision_note' => $note]);
        $this->tell($request->requester, new ApprovalDecided($request), $at, $at->lt($this->now->copy()->subDays(2)) ? $at->copy()->addHours(2) : null);
    }

    /** $notification as sent to $user at $at, read at $readAt if given; none older than three weeks. */
    private function tell(User $user, ApprovalRequested|ApprovalDecided $notification, Carbon $at, ?Carbon $readAt = null): void
    {
        if ($at->lt($this->now->copy()->subDays(21))) {
            return;
        }

        Carbon::setTestNow($at);
        $user->notify($notification);
        Carbon::setTestNow();
        if ($readAt) {
            $user->unreadNotifications()->where('data->approval_request_id', $notification->request->id)->update(['read_at' => $readAt]);
        }
    }

    /** To the members of status list $list, only for the last three weeks: older ones would have been cleared. Read after $readAfterDays if given. */
    private function sendNotice(VdrBatch $batch, string $list, Carbon $at, string $title, string $text, string $color, ?User $except = null, ?int $readAfterDays = null): void
    {
        if ($at->lt($this->now->copy()->subDays(21))) {
            return;
        }

        Carbon::setTestNow($at);
        foreach (StatusLists::members($list)->reject(fn (User $user) => $user->is($except)) as $user) {
            $user->notify(new VdrBatchNotice($batch, $title, $text, $color));
        }
        Carbon::setTestNow();

        if ($readAfterDays !== null && $at->lt($this->now->copy()->subDays($readAfterDays))) {
            $this->readNotices($batch, $at->copy()->addHours(3));
        }
    }

    /** Someone acted: the notices about the batch are read. */
    private function readNotices(VdrBatch $batch, Carbon $at): void
    {
        DB::table('notifications')->where('type', VdrBatchNotice::class)->whereNull('read_at')
            ->where('data->vdr_batch_id', $batch->id)->update(['read_at' => $at]);
    }

    /** A note to follow up; done a few days later unless it is from the last week. */
    private function note(VdrWorkorder|VdrBatch $subject, Carbon $at, string $remarks, string $action): void
    {
        $at = $this->past($at);
        $by = $this->pick(self::OFFICERS);
        $done = $at->lt($this->now->copy()->subDays(7)) && $this->chance(80)
            ? ['action' => $action, 'action_by' => $this->pick(self::OFFICERS), 'completed_at' => $at->copy()->addDays(mt_rand(1, 6))->min(today())]
            : [];

        VdrLog::create([
            'vdr_workorder_id' => $subject instanceof VdrBatch ? $subject->vdr_workorder_id : $subject->id,
            'vdr_batch_id' => $subject instanceof VdrBatch ? $subject->id : null,
            'kind' => 'note',
            'logged_at' => $at,
            'attend_by' => $by,
            'remarks' => $remarks,
            ...$done,
        ]);
    }

    private function log(VdrWorkorder|VdrBatch $subject, CarbonInterface $at, string $remarks, string $by): void
    {
        VdrLog::create([
            'vdr_workorder_id' => $subject instanceof VdrBatch ? $subject->vdr_workorder_id : $subject->id,
            'vdr_batch_id' => $subject instanceof VdrBatch ? $subject->id : null,
            'kind' => 'event',
            'logged_at' => $this->past(Carbon::parse($at)),
            'attend_by' => $by,
            'remarks' => $remarks,
        ]);
    }

    /** A few hours after $at, in office hours (8.30 am to 5.30 pm): past closing, the next morning. */
    private function later(CarbonInterface $at): Carbon
    {
        $next = Carbon::parse($at)->addMinutes(mt_rand(120, 480));
        if ($next->hour < 8 || ($next->hour === 8 && $next->minute < 30)) {
            return $next->setTime(8, 30)->addMinutes(mt_rand(0, 90));
        }
        if ($next->hour > 17 || ($next->hour === 17 && $next->minute > 30)) {
            return $next->addDay()->setTime(8, 30)->addMinutes(mt_rand(0, 90));
        }

        return $next;
    }

    /** Not later than half an hour ago. */
    private function past(Carbon $at): Carbon
    {
        return $at->copy()->min($this->now->copy()->subMinutes(30));
    }

    /**
     * A made-up worker from $country, applied for on $appliedAt under a workorder for Normal or $outsource workers: mostly
     * on the contractor's own biodata, now and then on CLAB's after an interview.
     *
     * @return array<string, mixed>
     */
    private function biodata(string $country, bool $outsource, CarbonInterface $appliedAt): array
    {
        $this->passportNo++;

        $roll = mt_rand(1, 100);
        $name = $this->name($country);
        $towns = WorkerProfileSeeder::TOWNS[$country];

        return [
            'biodata_type' => ($roll <= 65 ? 'own' : ($roll <= 72 ? 'clab_iv' : 'clab')).($outsource ? '_outsource' : ''),
            'name' => $name,
            'passport_no' => sprintf('%s%07d', self::PASSPORT_PREFIXES[$country], 3200000 + $this->passportNo * 37),
            'passport_issue_place' => $this->pick($towns),
            'passport_expires_at' => $appliedAt->copy()->addYears(mt_rand(3, 9))->addDays(mt_rand(0, 364)),
            'nationality' => $country,
            'gender' => 'M',
            'date_of_birth' => today()->subYears(mt_rand(21, 42))->subDays(mt_rand(0, 364)),
            'place_of_birth' => $this->pick($towns),
            'home_address' => WorkerProfileSeeder::homeAddress($country),
            'next_of_kin_name' => $this->pick(WorkerProfileSeeder::KIN[$country]).' '.Str::afterLast($name, ' '),
            'next_of_kin_relationship' => $this->pick(WorkerProfileSeeder::RELATIONSHIPS),
            'recruiter_id' => Recruiter::named($this->pick(self::RECRUITERS[$country]), $country)->id,
            'trade' => $this->chance(55) ? 'GW' : $this->pick($this->tradeCodes),
            'salary' => $this->pick([1700, 1700, 1800, 1900, 2000]),
        ];
    }

    /** A name not given yet in this country, if one is left after a few tries. */
    private function name(string $country): string
    {
        [$given, $family] = self::NAMES[$country];
        for ($try = 0; $try < 25; $try++) {
            $name = $this->pick($given).' '.$this->pick($family);
            if (! isset($this->usedNames[$name])) {
                break;
            }
        }
        $this->usedNames[$name] = true;

        return $name;
    }

    private function weightedCountry(): string
    {
        $roll = mt_rand(1, 100);
        foreach (self::COUNTRY_WEIGHTS as $country => $weight) {
            if (($roll -= $weight) <= 0) {
                return $country;
            }
        }

        return 'Indonesia';
    }

    private function chance(int $percent): bool
    {
        return mt_rand(1, 100) <= $percent;
    }

    private function pick(array $items): mixed
    {
        return $items[mt_rand(0, count($items) - 1)];
    }
}
