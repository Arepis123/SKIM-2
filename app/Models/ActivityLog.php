<?php

namespace App\Models;

use Database\Factories\ActivityLogFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Throwable;

/**
 * Who did what in SKIM (Super Admin > Activity Logs, and each user's page): every add, change and delete of a record,
 * with what changed (App\Listeners\RecordModelActivity), and every export, document opened or downloaded, email sent
 * and message to everyone (recordAction). Done by a user, by SKIM itself (a nightly job, or what SKIM does on its own
 * during a request: asSkim), by a command someone ran on the server (SERVER), or by someone not signed in. Each entry
 * has its module (MODULES), for the Activity Logs' module filter. A part of an application (PARTS: its approval
 * request, a step, a done mark, a tracking log entry) is named after the application and kept with it (parent_type,
 * parent_id), so it links to the application's page; a user's id is written down as their name then (USER_FIELDS). A
 * Super Admin's entries are marked as theirs when written (by_super_admin) and kept for good, as are a server
 * command's; the rest are kept KEEP_YEARS, then pruned each night. A decision made for someone else says whose it was
 * (actingFor). Writing to the log never stops what is being done: a failure is reported, not thrown.
 */
class ActivityLog extends Model
{
    /** @use HasFactory<ActivityLogFactory> */
    use HasFactory, MassPrunable;

    public $timestamps = false;

    protected $guarded = [];

    public const KEEP_YEARS = 2;

    /** Shown for what SKIM did by itself: a nightly job, queued work, or something done on its own during a request. */
    public const SKIM = 'SKIM (automatic)';

    /** Shown, as "Server: <command>", for what a command someone ran on the server did (skim:two-step, tinker). */
    public const SERVER = 'Server';

    /** Commands that are SKIM running itself, whoever started them: the schedule and the queue. */
    private const SKIM_COMMANDS = ['schedule:run', 'schedule:work', 'schedule:test', 'queue:work', 'queue:listen'];

    /** Shown for what was done before signing in: setting a password from the emailed link. */
    public const NOT_SIGNED_IN = 'Not signed in';

    public const ACTIONS = [
        'created' => ['label' => 'Added', 'color' => 'green'],
        'updated' => ['label' => 'Changed', 'color' => 'blue'],
        'deleted' => ['label' => 'Deleted', 'color' => 'red'],
        'exported' => ['label' => 'Exported', 'color' => 'violet'],
        'downloaded' => ['label' => 'Downloaded', 'color' => 'zinc'],
        'viewed' => ['label' => 'Opened', 'color' => 'sky'],
        'emailed' => ['label' => 'Emailed', 'color' => 'indigo'],
        'messaged' => ['label' => 'Sent message', 'color' => 'teal'],
        'switched' => ['label' => 'Switched account', 'color' => 'amber'],
    ];

    /**
     * Not logged: the log itself, sign-ins and trusted browsers (kept on their own), notifications (messages, not
     * records), each user's recently viewed records and personal tags (private to them), a worker's trades, bank
     * accounts and runaway checks (logged on the worker, each as one field: recordFieldChange; asking about runaways is
     * in the renewal's own log), a worker's past passports and permits (kept when the worker's passport or permit
     * changed, which is logged on the worker), and the fees on a receipt or payment advice (its total is logged when
     * issued, and each fee corrected as a field of it).
     */
    public const UNLOGGED_MODELS = [
        self::class, SignIn::class, TrustedBrowser::class, DatabaseNotification::class, RecentView::class, Tag::class,
        WorkerTrade::class, WorkerBankAccount::class, RunawayCheck::class, WorkerPastPassport::class, WorkerPastPermit::class,
        ReceiptLine::class, PaymentAdviceLine::class,
    ];

    /** The modules of the module filter, in menu order: SKIM's modules, then Super Admin's Configuration and Users. */
    public const MODULE_LABELS = [
        'contractor' => 'Contractor',
        'labour' => 'Labour',
        'local-transfer' => 'Local Transfer',
        'vdr' => 'VDR',
        'renewal' => 'Renewal',
        'finance' => 'Finance',
        'configuration' => 'Configuration',
        'users' => 'Users',
    ];

    /**
     * Each kind of record's module (a MODULE_LABELS key). A part of an application (PARTS) not listed is in the
     * application's module (moduleOf).
     */
    private const MODULES = [
        Contractor::class => 'contractor',
        ContractorDocument::class => 'contractor',
        Director::class => 'contractor',
        MembershipReminder::class => 'contractor',
        MembershipRenewal::class => 'contractor',
        SpecialPass::class => 'contractor',
        SpecialPassApplication::class => 'contractor',
        StatusChange::class => 'contractor',
        Worker::class => 'labour',
        WorkerContract::class => 'labour',
        WorkerDocument::class => 'labour',
        WorkerEmployment::class => 'labour',
        WorkerStatusChange::class => 'labour',
        LeaveApplication::class => 'labour',
        PoliceReport::class => 'labour',
        LocalTransfer::class => 'local-transfer',
        LocalTransferWorker::class => 'local-transfer',
        LocalTransferLog::class => 'local-transfer',
        LocalTransferDocument::class => 'local-transfer',
        VdrWorkorder::class => 'vdr',
        VdrBatch::class => 'vdr',
        VdrBatchWorker::class => 'vdr',
        VdrDocument::class => 'vdr',
        VdrLog::class => 'vdr',
        VdrQuota::class => 'vdr',
        PermitRenewal::class => 'renewal',
        PermitRenewalWorker::class => 'renewal',
        PermitRenewalLog::class => 'renewal',
        PermitRenewalEmail::class => 'renewal',
        OutsourceRenewal::class => 'renewal',
        OutsourceRenewalWorker::class => 'renewal',
        OutsourceRenewalLog::class => 'renewal',
        RenewalDocument::class => 'renewal',
        GreenCardReplacement::class => 'renewal',
        PaymentRequest::class => 'renewal',
        PaymentRequestWorker::class => 'renewal',
        PaymentRequestFile::class => 'renewal',
        PaymentAdvice::class => 'finance',
        Receipt::class => 'finance',
        ArrivalBatch::class => 'labour',
        ListOption::class => 'configuration',
        HomeBox::class => 'configuration',
        ClabSystem::class => 'configuration',
        Recruiter::class => 'configuration',
        Setting::class => 'configuration',
        ApprovalFlow::class => 'configuration',
        ApprovalFlowStep::class => 'configuration',
        ApprovalFlowStepChange::class => 'configuration',
        ApprovalDelegation::class => 'configuration',
        StatusListMember::class => 'configuration',
        User::class => 'users',
    ];

    /**
     * Left out of what changed: bookkeeping, and each user's own preferences. A part's pointers to its application
     * (PARTS) are left out too, and an approval step's to its setup: its name says which.
     */
    public const UNLOGGED_FIELDS = ['id', 'created_at', 'updated_at', 'approval_flow_id', 'approval_flow_step_id', 'legacy_key', 'remember_token', 'last_signed_in_at', 'menu_layout', 'notification_preferences', 'table_columns', 'email_templates'];

    /** Only that they changed is written down, never their values. */
    public const SECRET_FIELDS = ['password'];

    /**
     * Each record's page, for links from the log: by class, the route that shows it by its id, or null for one whose
     * page takes more than its id (ApprovalRequest::pageOf).
     */
    private const PAGES = [
        Worker::class => 'labour.workers.show',
        Contractor::class => 'contractors.show',
        LocalTransfer::class => 'local-transfers.show',
        VdrWorkorder::class => 'vdr.workorders.show',
        VdrBatch::class => 'vdr.batches.show',
        PermitRenewal::class => 'renewals.show',
        OutsourceRenewal::class => 'outsource-renewals.show',
        GreenCardReplacement::class => 'green-cards.show',
        PaymentAdvice::class => 'finance.advices.show',
        Receipt::class => 'finance.receipts.show',
        User::class => 'users.edit',
        LeaveApplication::class => null,
        SpecialPassApplication::class => null,
        PaymentRequest::class => null,
    ];

    /**
     * Records that are part of an application, not of their own: its approval request, a step of its approval,
     * a done mark, a tracking log entry, a worker's contract, a worker on a payment request, a receipt uploaded to one. relations: to the
     * application, tried in order (a workorder's log entry has no batch); pointers: its columns pointing there, left
     * out of what changed; text: the column saying what it was, written as the description of one added. Its entries
     * are named after the application ("VDR batch 569 · Approved by CEO"), in its module, and linked to its page
     * (parent_type, parent_id). A part of a part is named after the last application.
     *
     * @var array<class-string<Model>, array{relations: list<string>, pointers: list<string>, text: ?string}>
     */
    private const PARTS = [
        ApprovalRequest::class => ['relations' => ['subject'], 'pointers' => ['subject_type', 'subject_id'], 'text' => null],
        ApprovalRequestStep::class => ['relations' => ['subject'], 'pointers' => ['subject_type', 'subject_id', 'approval_request_id'], 'text' => null],
        DoneMark::class => ['relations' => ['subject'], 'pointers' => ['subject_type', 'subject_id'], 'text' => 'note'],
        VdrLog::class => ['relations' => ['batch', 'workorder'], 'pointers' => ['vdr_batch_id', 'vdr_workorder_id'], 'text' => 'remarks'],
        PermitRenewalLog::class => ['relations' => ['renewal'], 'pointers' => ['permit_renewal_id'], 'text' => 'remarks'],
        OutsourceRenewalLog::class => ['relations' => ['renewal'], 'pointers' => ['outsource_renewal_id'], 'text' => 'remarks'],
        LocalTransferLog::class => ['relations' => ['transfer'], 'pointers' => ['local_transfer_id'], 'text' => 'remarks'],
        WorkerContract::class => ['relations' => ['worker'], 'pointers' => ['worker_id'], 'text' => null],
        PaymentRequestWorker::class => ['relations' => ['paymentRequest'], 'pointers' => ['payment_request_id', 'outsource_renewal_worker_id', 'permit_renewal_worker_id', 'green_card_replacement_id', 'vdr_batch_worker_id', 'worker_id', 'contractor_id'], 'text' => null],
        PaymentRequestFile::class => ['relations' => ['paymentRequest'], 'pointers' => ['payment_request_id'], 'text' => null],
    ];

    /**
     * Fields holding a user's id, each with the fields beside it that hold their name: written down as the user's
     * name then ("#7" if there is none), or left out where a name is beside it. On every kind of record ('*'), and on
     * one kind only where the same field elsewhere holds a name (a leave's decided_by).
     *
     * @var array<string, array<string, list<string>>>
     */
    private const USER_FIELDS = [
        '*' => [
            'user_id' => ['by_name', 'by'], 'requested_by_id' => ['requested_by_name'],
            'done_user_id' => ['done_by'], 'requested_user_id' => ['requested_by'], 'uploaded_by_id' => ['uploaded_by'], 'created_by_id' => ['created_by_name'],
            'decided_by_id' => ['decided_by_name'], 'on_behalf_of_id' => ['on_behalf_of_name'], 'received_by_id' => ['received_by'], 'processed_by_id' => ['processed_by'], 'approver_id' => [], 'retired_by_id' => [],
        ],
        ApprovalRequest::class => ['requested_by' => ['requested_by_name'], 'decided_by' => ['decided_by_name']],
        ApprovalDelegation::class => ['approver_id' => ['approver_name'], 'stand_in_id' => ['stand_in_name'], 'set_by_id' => ['set_by_name'], 'ended_by_id' => ['ended_by_name']],
    ];

    /**
     * Fields whose column name reads wrong: a user's id, written down as their name (USER_FIELDS), and a step's by_name.
     * position, sent_by_id and hou_user_id are of entries until 24 Dec 2026.
     */
    private const FIELD_LABELS = [
        'payer_tin' => 'TIN number',
        'payer_roc' => 'ROC number',
        'rank' => 'Position', 'position' => 'Approval step (retired)', 'user_id' => 'User', 'sent_by_id' => 'Sent by', 'requested_by_id' => 'Requested by', 'hou_user_id' => 'HOU user',
        'done_user_id' => 'Done by user', 'requested_user_id' => 'Requested by user', 'uploaded_by_id' => 'Uploaded by user',
        'decided_by_id' => 'Decided by', 'on_behalf_of_id' => 'On behalf of', 'by_name' => 'By', 'can_reject' => 'Approvers may reject',
        'requested_by_name' => 'Requested by', 'decided_by_name' => 'Decided by', 'approver_id' => 'Approver',
        'retired_at' => 'Removed on', 'retired_by_id' => 'Removed by', 'on_behalf_of_name' => 'On behalf of', 'capacity' => 'Decided as',
        'approver_name' => 'Approver', 'stand_in_name' => 'Stand-in', 'starts_on' => 'From', 'ends_on' => 'To', 'set_by_name' => 'Set by', 'ended_by_name' => 'Ended by',
        'cv_printed_at' => 'CV printed', 'evisa_submitted_at' => 'eVisa submitted', 'evisa_printed_at' => 'eVisa printed', 'plks_printed_at' => 'Received from JIM',
        'is_ptm' => 'PTM', 'ptm_at' => 'PTM on', 'no_plks_at' => 'No PLKS since', 'no_plks_reason' => 'No PLKS reason',
        'no_green_card_at' => 'No green card since', 'plks_paid_at' => 'PLKS paid',
        'gc_processed_at' => 'GC/TP processed', 'gc_processed_by' => 'GC/TP processed by', 'gc_by_employer' => 'Green card paid by the employer', 'green_card_by_employer' => 'Green card paid by the employer', 'gc_paid_at' => 'Green card paid', 'proforma_invoice' => 'Proforma invoice no.',
        'eclab_payment_ref' => 'e-CLAB payment ref. no.', 'contractor_payment_ref' => 'Contractor\'s payment ref. no.',
    ];

    /** Seeding and the legacy import write thousands of records: not a person's doing (withoutRecording). */
    private static bool $paused = false;

    /** What SKIM does on its own during someone's request (asSkim), such as ending an account's access. */
    private static bool $bySkim = false;

    /** Whose step is being decided by someone else (actingFor): written on every entry made meanwhile. */
    private static ?User $onBehalfOf = null;

    /**
     * The artisan commands running in this process, outermost first, each with whether the schedule started it:
     * commandStarting and commandFinished keep it (AppServiceProvider), so an entry made with no one signed in says
     * which command made it.
     *
     * @var list<array{0: string, 1: bool}>
     */
    private static array $commands = [];

    protected function casts(): array
    {
        return ['fields' => 'array', 'occurred_at' => 'datetime', 'by_super_admin' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> whose step a decision was, when someone else made it */
    public function onBehalfOf(): BelongsTo
    {
        return $this->belongsTo(User::class, 'on_behalf_of_id');
    }

    /** Runs $callback with nothing logged: seeding, or bringing in legacy records. */
    public static function withoutRecording(callable $callback): mixed
    {
        $was = self::$paused;
        self::$paused = true;

        try {
            return $callback();
        } finally {
            self::$paused = $was;
        }
    }

    /**
     * Runs $callback with what it changes logged as done for $approver: a decision on their step made by someone else
     * (a Super Admin, or their stand-in). The entries keep $approver's name as it is now.
     */
    public static function actingFor(User $approver, callable $callback): mixed
    {
        $was = self::$onBehalfOf;
        self::$onBehalfOf = $approver;

        try {
            return $callback();
        } finally {
            self::$onBehalfOf = $was;
        }
    }

    /** An artisan command starts: $scheduled when the schedule started it (its task process, or schedule:run itself). */
    public static function commandStarting(string $command, bool $scheduled): void
    {
        self::$commands[] = [$command, $scheduled];
    }

    /** The innermost artisan command running has finished. */
    public static function commandFinished(): void
    {
        array_pop(self::$commands);
    }

    /** Runs $callback with what it changes logged as SKIM's doing, not the signed-in user's. */
    public static function asSkim(callable $callback): mixed
    {
        $was = self::$bySkim;
        self::$bySkim = true;

        try {
            return $callback();
        } finally {
            self::$bySkim = $was;
        }
    }

    /** A record added, changed or deleted ('created', 'updated', 'deleted'), with what changed. */
    public static function recordChange(string $action, Model $model): void
    {
        if (self::$paused || in_array($model::class, self::UNLOGGED_MODELS, true)) {
            return;
        }

        $changes = match ($action) {
            'created' => self::fields($model, $model->getAttributes(), fn ($value) => [null, $value]),
            'updated' => self::fields($model, array_intersect_key($model->getAttributes(), $model->getChanges()), fn ($value, string $field) => [$model->getRawOriginal($field), $value]),
            'deleted' => self::fields($model, $model->getRawOriginal(), fn ($value) => [$value, null]),
        };

        // A change to bookkeeping or preferences only is no one's business
        if ($action === 'updated' && $changes === []) {
            return;
        }

        $text = self::PARTS[$model::class]['text'] ?? null;

        self::write(self::about($model) + [
            'action' => $action,
            'fields' => $changes,
            'description' => $action === 'created' && $text !== null ? (Str::limit((string) $model->getAttribute($text), 250) ?: null) : null,
        ]);
    }

    /**
     * A change to one of the record's fields kept in rows of their own (a worker's trades), logged as the record's
     * change: what it was, and what it is now.
     */
    public static function recordFieldChange(Model $model, string $field, ?string $from, ?string $to): void
    {
        self::recordFieldChanges($model, [$field => [$from, $to]]);
    }

    /**
     * The same for several fields changed together, as one entry (a receipt's corrected fees).
     *
     * @param  array<string, array{0: ?string, 1: ?string}>  $changed  each field's [from, to]
     */
    public static function recordFieldChanges(Model $model, array $changed): void
    {
        $changed = array_filter($changed, fn (array $pair): bool => $pair[0] !== $pair[1]);

        if (self::$paused || in_array($model::class, self::UNLOGGED_MODELS, true)) {
            return;
        }

        $changes = self::fields($model, $changed, fn (array $pair) => $pair);

        if ($changes === []) {
            return;
        }

        self::write(self::about($model) + ['action' => 'updated', 'fields' => $changes]);
    }

    /**
     * An export ('exported') or a document downloaded ('downloaded'): what it was, and the record it came from if one.
     * Its module is the record's, or $module (a MODULE_LABELS key) for a list exported on its own.
     */
    public static function recordDownload(string $action, string $description, ?Model $subject = null, ?string $module = null): void
    {
        self::recordAction($action, $description, $subject, $module);
    }

    /**
     * Something done that isn't a change to a record ($action, an ACTIONS key): what it was, and the record it was
     * about if one. Its module is the record's, or $module (a MODULE_LABELS key).
     */
    public static function recordAction(string $action, string $description, ?Model $subject = null, ?string $module = null): void
    {
        if (self::$paused) {
            return;
        }

        $about = $subject ? self::about($subject) : [];

        self::write([
            'action' => $action,
            'description' => Str::limit($description, 250),
            'module' => $module ?? $about['module'] ?? null,
        ] + $about);
    }

    /**
     * The record an entry is about, as written down: its kind, id, name and module, and for a part (PARTS) the
     * application it is part of. Naming it never stops the entry: a failure is reported, and it is named by its id.
     *
     * @return array{module: ?string, subject_type: string, subject_id: ?int, subject_name: string, parent_type: ?string, parent_id: ?int}
     */
    private static function about(Model $model): array
    {
        try {
            $application = self::applicationOf($model);
            $name = self::nameOf($model, $application);
        } catch (Throwable $e) {
            report($e);
            [$application, $name] = [null, '#'.$model->getKey()];
        }

        return [
            'module' => self::moduleOf($model, $application),
            'subject_type' => $model->getMorphClass(),
            'subject_id' => self::idOf($model),
            'subject_name' => $name,
            'parent_type' => $application?->getMorphClass(),
            'parent_id' => $application ? self::idOf($application) : null,
        ];
    }

    /** The application $model is part of (PARTS), or null: a record of its own, or a part whose application is gone. */
    private static function applicationOf(Model $model): ?Model
    {
        $record = $model;

        while (isset(self::PARTS[$record::class])) {
            $part = $record;
            $record = null;

            foreach (self::PARTS[$part::class]['relations'] as $relation) {
                if ($record = $part->{$relation}) {
                    break;
                }
            }

            if ($record === null) {
                return null;
            }
        }

        return $record === $model ? null : $record;
    }

    /** What a part is, after its application's name: "approval request", "Approved by CEO", "returned at “Verified by Finance”". */
    private static function partLabel(Model $part): string
    {
        return match (true) {
            $part instanceof ApprovalRequest => 'approval request',
            $part instanceof ApprovalRequestStep => $part->name,
            $part instanceof DoneMark => $part->isUndo() ? 'done undone' : 'marked as done',
            $part instanceof WorkerContract => 'contract',
            $part instanceof PaymentRequestWorker => $part->name !== '' ? "{$part->name} ({$part->passport_no})" : 'worker',
            $part instanceof PaymentRequestFile => "receipt {$part->file_name}",
            method_exists($part, 'stepLabel') => $part->isReturned() ? 'returned at “'.$part->stepLabel().'”' : $part->stepLabel(),
            default => 'tracking log',
        };
    }

    /**
     * The module a record is in: by its kind, or for a part (PARTS) its application's, or for one about another
     * record whose application is gone, that kind of record's.
     */
    public static function moduleOf(Model $model, ?Model $application = null): ?string
    {
        // A payment request, and what is part of one, is Renewal's or VDR's by its kind
        if (($request = $application ?? $model) instanceof PaymentRequest && $request->kind) {
            return $request->module();
        }

        return self::MODULES[$model::class] ?? ($application ? self::moduleOf($application) : self::moduleOfType($model->getAttribute('subject_type')));
    }

    /** The module of a kind of record, as stored (subject_type: a class or its morph alias). */
    public static function moduleOfType(?string $subjectType): ?string
    {
        return $subjectType ? self::MODULES[Relation::getMorphedModel($subjectType) ?? $subjectType] ?? null : null;
    }

    /** @param  array<string, mixed>  $attributes */
    private static function write(array $attributes): void
    {
        $user = self::$bySkim ? null : auth()->user();

        // SKIM's own doing is no one's decision for someone else
        $for = self::$bySkim ? null : self::$onBehalfOf;

        try {
            static::create($attributes + [
                'user_id' => $user?->id,
                'user_name' => $user?->name ?? self::nobody(),
                'by_super_admin' => (bool) $user?->isSuperAdmin(),
                'on_behalf_of_id' => $for?->id,
                'on_behalf_of_name' => $for?->name,
                'ip_address' => app()->runningInConsole() ? null : request()->ip(),
                'occurred_at' => now(),
            ]);
        } catch (Throwable $e) {
            // What was being done goes ahead: a missing log entry is reported, a refused save would be worse
            report($e);
        }
    }

    /**
     * Who an entry made with no one signed in is put down to: SKIM for its own doing (asSkim, the schedule, the queue,
     * or a command whose start wasn't seen, as in tests), "Server: <command>" for a command someone ran by hand, and
     * NOT_SIGNED_IN for a visitor to a page.
     */
    private static function nobody(): string
    {
        [$command, $scheduled] = self::$commands[0] ?? [null, false];

        return match (true) {
            self::$bySkim => self::SKIM,
            $command !== null && ! $scheduled && ! in_array($command, self::SKIM_COMMANDS, true) => self::SERVER.': '.$command,
            app()->runningInConsole() => self::SKIM,
            default => self::NOT_SIGNED_IN,
        };
    }

    /** The record's id, kept to find it again; a record whose id isn't a number keeps only its name. */
    private static function idOf(Model $model): ?int
    {
        $key = $model->getKey();

        return is_int($key) || (is_string($key) && ctype_digit($key)) ? (int) $key : null;
    }

    /**
     * $model's fields worth writing down, each as [from, to]: not bookkeeping, not a part's pointers to its application,
     * nothing empty, secrets as "changed" only, and a user's id as their name (USER_FIELDS), or left out where their
     * name is beside it.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private static function fields(Model $model, array $values, callable $fromTo): array
    {
        $leftOut = [...self::UNLOGGED_FIELDS, ...(self::PARTS[$model::class]['pointers'] ?? [])];
        $userFields = (self::USER_FIELDS[$model::class] ?? []) + self::USER_FIELDS['*'];
        $attributes = $model->getAttributes() + $model->getRawOriginal();
        $pairs = [];

        foreach ($values as $field => $value) {
            $namedBeside = isset($userFields[$field]) && array_intersect($userFields[$field], array_keys($attributes)) !== [];

            if (! in_array($field, $leftOut, true) && ! $namedBeside) {
                $pairs[$field] = $fromTo($value, $field);
            }
        }

        $ids = collect(array_intersect_key($pairs, $userFields))->flatten()->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique()->values()->all();
        $names = $ids === [] ? [] : self::userNames($ids);
        $fields = [];

        foreach ($pairs as $field => $pair) {
            [$from, $to] = array_map(fn ($value) => self::text(isset($userFields[$field]) && is_numeric($value) ? ($names[(int) $value] ?? '#'.$value) : $value), $pair);

            if ($from === null && $to === null) {
                continue;
            }

            $fields[$field] = in_array($field, self::SECRET_FIELDS, true) ? ['(hidden)', '(changed)'] : [$from, $to];
        }

        return $fields;
    }

    /**
     * The names of the users with $ids, by id: the signed-in user's without a query, the rest in one.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private static function userNames(array $ids): array
    {
        $me = auth()->user();
        $names = $me && in_array($me->id, $ids, true) ? [$me->id => $me->name] : [];
        $others = array_values(array_diff($ids, array_keys($names)));

        try {
            return $names + ($others === [] ? [] : User::whereKey($others)->pluck('name', 'id')->all());
        } catch (Throwable $e) {
            report($e);

            return $names;
        }
    }

    private static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null || $value === '' => null,
            is_bool($value) => $value ? 'Yes' : 'No',
            is_scalar($value) => Str::limit((string) $value, 250),
            default => Str::limit((string) json_encode($value), 250),
        };
    }

    /**
     * What the record was called, to know it by after it is gone: its number, or its name, or its id. A part (PARTS)
     * is named after its $application: "VDR batch 569 · Approved by CEO".
     */
    private static function nameOf(Model $model, ?Model $application = null): string
    {
        if (isset(self::PARTS[$model::class])) {
            return $application
                ? Str::limit(self::typeLabel($application->getMorphClass()).' '.self::nameOf($application).' · '.self::partLabel($model), 250)
                : '#'.$model->getKey();
        }

        // A step of a kind of application's approval setup: which kind
        if ($model instanceof ApprovalFlowStep && $model->flow) {
            return Str::limit($model->flow->label().': '.$model->name, 250);
        }
        if ($model instanceof ApprovalFlow) {
            return $model->label();
        }

        if ($model instanceof ApprovalDelegation) {
            return Str::limit("{$model->stand_in_name} for {$model->approver_name}, {$model->dates()}", 250);
        }

        $attributes = $model->getAttributes();

        foreach (['reference_no', 'batch_no', 'workorder_no', 'approval_no', 'pass_no', 'name', 'worker_name', 'value', 'file_name', 'key', 'receipt_no', 'advice_no'] as $field) {
            if (filled($attributes[$field] ?? null)) {
                $also = match ($field) {
                    'name', 'worker_name' => $attributes['passport_no'] ?? $attributes['clab_id'] ?? null,
                    'pass_no' => $attributes['worker_name'] ?? null,
                    default => null,
                };

                return Str::limit($attributes[$field].(filled($also) ? " ({$also})" : ''), 250);
            }
        }

        return '#'.$model->getKey();
    }

    /** The record's class, from its morph alias ("vdr_batch") or class name. */
    public function subjectClass(): ?string
    {
        return $this->subject_type ? (Relation::getMorphedModel($this->subject_type) ?? $this->subject_type) : null;
    }

    /** What kind of record, as people say it: "Worker", "Local transfer", "VDR batch". */
    public function subjectTypeLabel(): ?string
    {
        return self::typeLabel($this->subject_type);
    }

    /** A kind of record as people say it, from its class name; a permit renewal's records are "PLKS renewal …", as on screen. */
    public static function typeLabel(?string $subjectType): ?string
    {
        if (! $subjectType) {
            return null;
        }

        $label = self::withAcronyms(Str::ucfirst(Str::lower(Str::headline(class_basename(Relation::getMorphedModel($subjectType) ?? $subjectType)))));

        return preg_replace(['/^Permit renewal\b/', '/^Approval delegation\b/'], ['PLKS renewal', 'Stand-in'], $label);
    }

    /** "Clab id" as people write it: "CLAB ID". */
    private static function withAcronyms(string $label): string
    {
        return preg_replace_callback('/\b(vdr|clab|plks|cidb|ssm|pic|jim|ic|ip|id|hou|ceo|sst)\b/i', fn (array $match) => Str::upper($match[1]), $label);
    }

    /** The record an entry is listed with (Activity Logs' "All entries on …"): the application of a part, or its own, as "type:id". */
    public function aboutKey(): ?string
    {
        return match (true) {
            $this->parent_type !== null && $this->parent_id !== null => "{$this->parent_type}:{$this->parent_id}",
            $this->subject_type !== null && $this->subject_id !== null => "{$this->subject_type}:{$this->subject_id}",
            default => null,
        };
    }

    /** That record in words: "VDR batch 569". */
    public function aboutLabel(): string
    {
        return $this->parent_type !== null
            ? Str::before((string) $this->subject_name, ' · ')
            : trim($this->subjectTypeLabel().' '.$this->subject_name);
    }

    /**
     * Each entry's page, for the entries whose record (for a part, its application) still exists and has one: one
     * query per kind of record.
     *
     * @param  iterable<int, self>  $logs
     * @return array<int, string> URLs by entry id
     */
    public static function pagesFor(iterable $logs): array
    {
        $urls = [];
        $targets = collect($logs)
            ->map(fn (self $log) => ['log' => $log] + ($log->parent_type !== null
                ? ['class' => Relation::getMorphedModel($log->parent_type) ?? $log->parent_type, 'id' => $log->parent_id]
                : ['class' => $log->subjectClass(), 'id' => $log->subject_id]))
            ->filter(fn (array $target) => $target['class'] !== null && $target['id'] !== null && array_key_exists($target['class'], self::PAGES));

        foreach ($targets->groupBy('class') as $class => $group) {
            $records = $class::whereKey($group->pluck('id')->unique()->all())->get()->keyBy(fn (Model $record) => $record->getKey());

            foreach ($group as $target) {
                if ($record = $records->get($target['id'])) {
                    $url = self::PAGES[$class] !== null ? route(self::PAGES[$class], $target['id']) : ApprovalRequest::pageOf($record);
                    if ($url !== null) {
                        $urls[$target['log']->id] = $url;
                    }
                }
            }
        }

        return $urls;
    }

    /**
     * In a word or two: which fields changed ("Status, Permit no. and 2 more"), or what was done (an export, a document
     * opened, a change to many records at once). An added or deleted record says what it was when that is written down
     * (a tracking log's remarks), else how many fields it had.
     */
    public function summary(): string
    {
        $fields = array_map(fn (string $field) => self::fieldLabel($field), array_keys($this->fields ?? []));

        return match (true) {
            $this->action === 'updated' && $fields === [] => $this->description ?? '',
            $this->action === 'updated' => count($fields) > 3
                ? implode(', ', array_slice($fields, 0, 3)).' and '.(count($fields) - 3).' more'
                : Arr::join($fields, ', ', ' and '),
            in_array($this->action, ['created', 'deleted'], true) => $this->description ?? count($fields).' '.Str::plural('field', count($fields)),
            default => $this->description ?? '',
        };
    }

    public function actionLabel(): string
    {
        return self::ACTIONS[$this->action]['label'] ?? $this->action;
    }

    public function actionColor(): string
    {
        return self::ACTIONS[$this->action]['color'] ?? 'zinc';
    }

    /** A field as people read it: "permit_expires_at" is "Permit expires at", "clab_id" is "CLAB ID", "hou_by" is "HOU by". */
    public static function fieldLabel(string $field): string
    {
        return self::FIELD_LABELS[$field] ?? self::withAcronyms(Str::ucfirst(str_replace('_', ' ', $field)));
    }

    /** Older than KEEP_YEARS, except a Super Admin's and a server command's: those are kept for good. */
    public function prunable(): Builder
    {
        return static::where('occurred_at', '<', now()->subYears(self::KEEP_YEARS))
            ->where('by_super_admin', false)
            ->where(fn (Builder $query) => $query->whereNotNull('user_id')->orWhere('user_name', 'not like', self::SERVER.': %'));
    }

    /** Done by a command someone ran on the server: Activity Logs' "Server commands". */
    public function scopeByServerCommand(Builder $query): void
    {
        $query->whereNull('user_id')->where('user_name', 'like', self::SERVER.': %');
    }
}
