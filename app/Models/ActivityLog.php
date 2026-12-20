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
 * with what changed (App\Listeners\RecordModelActivity), and every export and document download (recordDownload).
 * Done by a user, by SKIM itself (a nightly job, or what SKIM does on its own during a request: asSkim), or by
 * someone not signed in. Each entry has its module (MODULES), for the Activity Logs' module filter. Kept KEEP_YEARS,
 * then pruned each night. Writing to the log never stops what is being done: a failure is reported, not thrown.
 */
class ActivityLog extends Model
{
    /** @use HasFactory<ActivityLogFactory> */
    use HasFactory, MassPrunable;

    public $timestamps = false;

    protected $guarded = [];

    public const KEEP_YEARS = 2;

    /** Shown for what SKIM did by itself. */
    public const SKIM = 'SKIM (automatic)';

    /** Shown for what was done before signing in: setting a password from the emailed link. */
    public const NOT_SIGNED_IN = 'Not signed in';

    public const ACTIONS = [
        'created' => ['label' => 'Added', 'color' => 'green'],
        'updated' => ['label' => 'Changed', 'color' => 'blue'],
        'deleted' => ['label' => 'Deleted', 'color' => 'red'],
        'exported' => ['label' => 'Exported', 'color' => 'violet'],
        'downloaded' => ['label' => 'Downloaded', 'color' => 'zinc'],
    ];

    /**
     * Not logged: the log itself, sign-ins and trusted browsers (kept on their own), notifications (messages, not
     * records), and each user's recently viewed records and Home boxes.
     */
    public const UNLOGGED_MODELS = [
        self::class, SignIn::class, TrustedBrowser::class, DatabaseNotification::class, RecentView::class, HomeBox::class, Tag::class,
    ];

    /** The modules of the module filter, in menu order: SKIM's modules, then Super Admin's Configuration and Users. */
    public const MODULE_LABELS = [
        'contractor' => 'Contractor',
        'labour' => 'Labour',
        'local-transfer' => 'Local Transfer',
        'vdr' => 'VDR',
        'renewal' => 'Renewal',
        'configuration' => 'Configuration',
        'users' => 'Users',
    ];

    /**
     * Each kind of record's module (a MODULE_LABELS key). An approval request or a done mark is in its subject's
     * module (moduleOf).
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
        VdrWorkorder::class => 'vdr',
        VdrBatch::class => 'vdr',
        VdrBatchWorker::class => 'vdr',
        VdrApprovalStep::class => 'vdr',
        VdrBiodata::class => 'vdr',
        VdrDocument::class => 'vdr',
        VdrLog::class => 'vdr',
        VdrQuota::class => 'vdr',
        PermitRenewal::class => 'renewal',
        PermitRenewalWorker::class => 'renewal',
        PermitRenewalApprovalStep::class => 'renewal',
        PermitRenewalLog::class => 'renewal',
        OutsourceRenewal::class => 'renewal',
        OutsourceRenewalWorker::class => 'renewal',
        OutsourceRenewalApprovalStep::class => 'renewal',
        OutsourceRenewalLog::class => 'renewal',
        PaymentRequest::class => 'renewal',
        PaymentRequestApprovalStep::class => 'renewal',
        ArrivalBatch::class => 'labour',
        ListOption::class => 'configuration',
        ClabSystem::class => 'configuration',
        Recruiter::class => 'configuration',
        Setting::class => 'configuration',
        User::class => 'users',
    ];

    /** Left out of what changed: bookkeeping, and each user's own preferences. */
    public const UNLOGGED_FIELDS = ['id', 'created_at', 'updated_at', 'remember_token', 'last_signed_in_at', 'menu_layout', 'notification_preferences'];

    /** Only that they changed is written down, never their values. */
    public const SECRET_FIELDS = ['password'];

    /** Each record's page, for links from the log: by class, the route that shows it. */
    private const PAGES = [
        Worker::class => 'labour.workers.show',
        Contractor::class => 'contractors.show',
        LocalTransfer::class => 'local-transfers.show',
        VdrWorkorder::class => 'vdr.workorders.show',
        VdrBatch::class => 'vdr.batches.show',
        PermitRenewal::class => 'renewals.show',
        OutsourceRenewal::class => 'outsource-renewals.show',
        User::class => 'users.edit',
    ];

    /** Seeding and the legacy import write thousands of records: not a person's doing (withoutRecording). */
    private static bool $paused = false;

    /** What SKIM does on its own during someone's request (asSkim), such as ending an account's access. */
    private static bool $bySkim = false;

    protected function casts(): array
    {
        return ['fields' => 'array', 'occurred_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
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
            'created' => self::fields($model->getAttributes(), fn ($value) => [null, $value]),
            'updated' => self::fields(array_intersect_key($model->getAttributes(), $model->getChanges()), fn ($value, string $field) => [$model->getRawOriginal($field), $value]),
            'deleted' => self::fields($model->getRawOriginal(), fn ($value) => [$value, null]),
        };

        // A change to bookkeeping or preferences only is no one's business
        if ($action === 'updated' && $changes === []) {
            return;
        }

        self::write([
            'action' => $action,
            'module' => self::moduleOf($model),
            'subject_type' => $model->getMorphClass(),
            'subject_id' => self::idOf($model),
            'subject_name' => self::nameOf($model),
            'fields' => $changes,
        ]);
    }

    /**
     * An export ('exported') or a document downloaded ('downloaded'): what it was, and the record it came from if one.
     * Its module is the record's, or $module (a MODULE_LABELS key) for a list exported on its own.
     */
    public static function recordDownload(string $action, string $description, ?Model $subject = null, ?string $module = null): void
    {
        if (self::$paused) {
            return;
        }

        self::write([
            'action' => $action,
            'module' => $module ?? ($subject ? self::moduleOf($subject) : null),
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject ? self::idOf($subject) : null,
            'subject_name' => $subject ? self::nameOf($subject) : null,
            'description' => Str::limit($description, 250),
        ]);
    }

    /** The module a record is in: by its kind, or for one about another record (an approval request), that record's. */
    public static function moduleOf(Model $model): ?string
    {
        return self::MODULES[$model::class] ?? self::moduleOfType($model->getAttribute('subject_type'));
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

        try {
            static::create($attributes + [
                'user_id' => $user?->id,
                'user_name' => $user?->name ?? (self::$bySkim || app()->runningInConsole() ? self::SKIM : self::NOT_SIGNED_IN),
                'ip_address' => app()->runningInConsole() ? null : request()->ip(),
                'occurred_at' => now(),
            ]);
        } catch (Throwable $e) {
            // What was being done goes ahead: a missing log entry is reported, a refused save would be worse
            report($e);
        }
    }

    /** The record's id, kept to find it again; a record whose id isn't a number keeps only its name. */
    private static function idOf(Model $model): ?int
    {
        $key = $model->getKey();

        return is_int($key) || (is_string($key) && ctype_digit($key)) ? (int) $key : null;
    }

    /**
     * The fields worth writing down, each as [from, to]: not bookkeeping, nothing empty, and secrets as "changed" only.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    private static function fields(array $values, callable $fromTo): array
    {
        $fields = [];

        foreach ($values as $field => $value) {
            if (in_array($field, self::UNLOGGED_FIELDS, true)) {
                continue;
            }

            [$from, $to] = array_map(fn ($value) => self::text($value), $fromTo($value, $field));

            if ($from === null && $to === null) {
                continue;
            }

            $fields[$field] = in_array($field, self::SECRET_FIELDS, true) ? ['(hidden)', '(changed)'] : [$from, $to];
        }

        return $fields;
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

    /** What the record was called, to know it by after it is gone: its number, or its name, or its id. */
    private static function nameOf(Model $model): string
    {
        $attributes = $model->getAttributes();

        foreach (['reference_no', 'batch_no', 'workorder_no', 'approval_no', 'name', 'value', 'file_name'] as $field) {
            if (filled($attributes[$field] ?? null)) {
                $also = $attributes['passport_no'] ?? $attributes['clab_id'] ?? null;

                return Str::limit($attributes[$field].($field === 'name' && filled($also) ? " ({$also})" : ''), 250);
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

    public static function typeLabel(?string $subjectType): ?string
    {
        if (! $subjectType) {
            return null;
        }

        return self::withAcronyms(Str::ucfirst(Str::lower(Str::headline(class_basename(Relation::getMorphedModel($subjectType) ?? $subjectType)))));
    }

    /** "Clab id" as people write it: "CLAB ID". */
    private static function withAcronyms(string $label): string
    {
        return preg_replace_callback('/\b(vdr|clab|plks|cidb|ssm|pic|jim|ic|ip|id)\b/i', fn (array $match) => Str::upper($match[1]), $label);
    }

    /**
     * Each entry's record page, for the entries whose record still exists and has one: one query per kind of record.
     *
     * @param  iterable<int, self>  $logs
     * @return array<int, string> URLs by entry id
     */
    public static function pagesFor(iterable $logs): array
    {
        $urls = [];
        $linkable = collect($logs)->filter(fn (self $log) => isset(self::PAGES[$log->subjectClass()]));

        foreach ($linkable->groupBy(fn (self $log) => $log->subjectClass()) as $class => $group) {
            $existing = $class::whereKey($group->pluck('subject_id')->unique()->all())->pluck((new $class)->getKeyName())->flip();

            foreach ($group as $log) {
                if ($existing->has($log->subject_id)) {
                    $urls[$log->id] = route(self::PAGES[$class], $log->subject_id);
                }
            }
        }

        return $urls;
    }

    /** In a word or two: what was exported or downloaded, or which fields changed ("Status, Permit no. and 2 more"). */
    public function summary(): string
    {
        $fields = array_map(fn (string $field) => self::fieldLabel($field), array_keys($this->fields ?? []));

        return match ($this->action) {
            'updated' => count($fields) > 3
                ? implode(', ', array_slice($fields, 0, 3)).' and '.(count($fields) - 3).' more'
                : Arr::join($fields, ', ', ' and '),
            'created', 'deleted' => count($fields).' '.Str::plural('field', count($fields)),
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

    /** A field as people read it: "permit_expires_at" is "Permit expires at", "clab_id" is "CLAB ID". */
    public static function fieldLabel(string $field): string
    {
        return self::withAcronyms(Str::ucfirst(str_replace('_', ' ', $field)));
    }

    public function prunable(): Builder
    {
        return static::where('occurred_at', '<', now()->subYears(self::KEEP_YEARS));
    }
}
