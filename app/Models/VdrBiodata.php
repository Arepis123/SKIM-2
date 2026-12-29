<?php

namespace App\Models;

use App\Support\OptionLists;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A candidate's biodata, keyed in or uploaded by staff (VDR > Candidates) until the recruitment system supplies it,
 * with what the legacy "Add Labour in Batch" form held: place of birth, passport, home address, next of kin and salary.
 * OWN biodata is the contractor's own candidate, so only that contractor can apply for them; CLAB biodata is CLAB's
 * candidate, open to any contractor. A candidate can be applied for in one batch only, unless that batch was rejected
 * in approval and freed them (VdrBatch::undo()). Someone brought in before, who has left since (Worker::notLeft()), comes
 * again as a new candidate.
 *
 * Their details can change until the batch they are in is received: while it is a draft, its copy of them follows. After
 * the handover, a passport no. put right in Labour is put right here too (Worker::carryPassportToOpenBatch()).
 * What a candidate must have is said once here (rules()), for the form and the upload.
 */
class VdrBiodata extends Model
{
    protected $table = 'vdr_biodata';

    protected $guarded = [];

    public const TYPES = ['own' => 'OWN', 'clab' => 'CLAB'];

    public const GENDERS = ['M' => 'Male', 'F' => 'Female'];

    /** Source countries CLAB brings construction workers from. */
    public const COUNTRIES = ['Indonesia', 'Bangladesh', 'Nepal', 'Myanmar', 'India', 'Vietnam', 'Pakistan', 'Thailand', 'Sri Lanka'];

    /** Where a candidate stands (for the list's filter). */
    public const STATES = ['available' => 'Available', 'in_batch' => 'In a batch'];

    /** What staff key in, each with its label: a candidate's columns. */
    public const LABELS = [
        'name' => 'Name', 'passport_no' => 'Passport no.', 'passport_issue_place' => 'Place of issue', 'passport_expires_at' => 'Passport expiry',
        'gender' => 'Gender', 'date_of_birth' => 'Date of birth', 'place_of_birth' => 'Place of birth', 'nationality' => 'Country',
        'type' => 'Biodata', 'contractor_id' => 'Contractor', 'recruiter_id' => 'Recruiter', 'trade' => 'Trade', 'salary' => 'Salary (RM)',
        'home_address' => 'Home address', 'next_of_kin_name' => 'Next of kin', 'next_of_kin_relationship' => 'Relationship',
        'reference_no' => 'Reference no.', 'received_at' => 'Date received',
    ];

    /** Fixed once in a batch: the batch is for one country, under one contractor's workorder. */
    public const FIXED_IN_BATCH = ['nationality', 'type', 'contractor_id'];

    /** Copied to the batch worker, so a change follows there while the batch is a draft. */
    private const COPIED_TO_BATCH = ['name', 'passport_no', 'recruiter_id'];

    /** SKIM's reference nos. run from here each year: BIO-26-10001. */
    private const FIRST_NO = 10001;

    protected function casts(): array
    {
        return ['date_of_birth' => 'date', 'passport_expires_at' => 'date', 'salary' => 'decimal:2', 'received_at' => 'date'];
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function recruiter(): BelongsTo
    {
        return $this->belongsTo(Recruiter::class);
    }

    /** The batch worker made from this biodata, once applied for. */
    public function batchWorker(): HasOne
    {
        return $this->hasOne(VdrBatchWorker::class);
    }

    /** Candidates from $country that $workorder's contractor can still apply for: theirs or CLAB's, not in a batch yet. */
    public function scopeAvailableFor(Builder $query, VdrWorkorder $workorder, string $country): Builder
    {
        return $query->where('nationality', $country)
            ->whereDoesntHave('batchWorker')
            ->where(fn ($q) => $q->where('type', 'clab')
                ->orWhere(fn ($q) => $q->where('type', 'own')->where('contractor_id', $workorder->contractor_id)));
    }

    /** Candidates in $state (a STATES key). */
    public function scopeInState(Builder $query, string $state): Builder
    {
        return match ($state) {
            'available' => $query->whereDoesntHave('batchWorker'),
            'in_batch' => $query->whereHas('batchWorker'),
            default => $query,
        };
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? strtoupper($this->type);
    }

    // ----- Keyed in by staff -----

    /**
     * Details as they are saved: trimmed, nothing empty, the passport no. in capitals without spaces. CLAB biodata has
     * no contractor.
     *
     * @param  array<string, mixed>  $details  by column (LABELS)
     * @return array<string, mixed>
     */
    public static function cleaned(array $details): array
    {
        $clean = [];
        foreach (array_keys(self::LABELS) as $column) {
            $value = $details[$column] ?? null;
            $value = is_scalar($value) ? trim((string) $value) : null;
            $clean[$column] = $value === '' ? null : $value;
        }
        $clean['name'] = $clean['name'] === null ? null : Str::squish($clean['name']);
        $clean['passport_no'] = Worker::cleanPassportNo($clean['passport_no']);
        $clean['reference_no'] = $clean['reference_no'] === null ? null : mb_strtoupper($clean['reference_no']);
        if ($clean['type'] === 'clab') {
            $clean['contractor_id'] = null;
        }

        return $clean;
    }

    /**
     * What a candidate's details (cleaned()) must be, by column: a new candidate's, or $candidate's as changed. A new
     * one's passport must still be valid, and OWN biodata needs its contractor.
     *
     * @param  array<string, mixed>  $details
     * @return array<string, list<mixed>>
     */
    public static function rules(array $details, ?self $candidate = null): array
    {
        $text = ['nullable', 'string', 'max:120'];
        $date = 'date_format:Y-m-d';
        $orOwn = fn (string $table, string $column, mixed $value, ?int $own) => Rule::exists($table, 'id')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where($column, $value)->when($own, fn ($q) => $q->orWhere('id', $own))));

        return [
            'name' => ['required', 'string', 'max:120'],
            'passport_no' => ['required', 'string', 'max:20', function (string $attribute, mixed $value, Closure $fail) use ($candidate): void {
                if ($problem = self::passportProblem((string) $value, $candidate)) {
                    $fail($problem);
                }
            }],
            'passport_issue_place' => $text,
            'passport_expires_at' => ['bail', 'required', $date, ...($candidate ? [] : ['after:today'])],
            'gender' => ['required', Rule::in(array_keys(self::GENDERS))],
            'date_of_birth' => ['bail', 'required', $date, 'before_or_equal:'.today()->subYears(18)->toDateString()],
            'place_of_birth' => $text,
            'nationality' => ['required', Rule::in([...self::COUNTRIES, ...array_filter([$candidate?->nationality])])],
            'type' => ['required', Rule::in(array_keys(self::TYPES))],
            'contractor_id' => [Rule::requiredIf($details['type'] === 'own'), 'nullable', $orOwn('contractors', 'status', 'active', $candidate?->contractor_id)],
            'recruiter_id' => ['nullable', $orOwn('recruiters', 'is_active', true, $candidate?->recruiter_id)],
            'trade' => ['required', Rule::in(array_keys(OptionLists::codes('work-trades', $candidate?->trade)))],
            'salary' => ['nullable', 'numeric', 'min:0', 'max:99999'],
            'home_address' => ['nullable', 'string', 'max:255'],
            'next_of_kin_name' => $text,
            'next_of_kin_relationship' => ['nullable', 'string', 'max:40'],
            'reference_no' => [$candidate ? 'required' : 'nullable', 'string', 'max:50', Rule::unique('vdr_biodata', 'reference_no')->ignore($candidate?->id)],
            'received_at' => ['bail', $candidate ? 'required' : 'nullable', $date, 'before_or_equal:today'],
        ];
    }

    /** @return array<string, string> by "column.rule" */
    public static function messages(): array
    {
        return [
            'passport_expires_at.after' => 'The passport has expired.',
            'date_of_birth.before_or_equal' => 'The candidate must be at least 18 years old.',
            'nationality.in' => 'Choose one of these countries: '.implode(', ', self::COUNTRIES).'.',
            'type.in' => 'Biodata is OWN or CLAB.',
            'gender.in' => 'Gender is Male or Female.',
            'trade.in' => 'Choose a trade from the work trades list.',
            'contractor_id.required' => 'OWN biodata needs its contractor.',
            'contractor_id.exists' => 'Choose an active contractor.',
            'recruiter_id.exists' => 'Choose a recruiter from the list.',
            'reference_no.unique' => 'Another candidate has this reference no.',
            'received_at.before_or_equal' => 'The date received cannot be in the future.',
        ] + collect(['passport_expires_at', 'date_of_birth', 'received_at'])
            ->mapWithKeys(fn (string $column) => ["{$column}.date_format" => self::LABELS[$column].' must be a date, such as 31/12/1995.'])->all();
    }

    /**
     * Who has $passportNo already, another candidate or a worker in Labour who has not left, or null: $candidate can have it.
     *
     * @param  bool  $held  read again as it is saved, and kept from others until it is: two staff can't both be told it is free
     */
    private static function passportProblem(string $passportNo, ?self $candidate, bool $held = false): ?string
    {
        $other = self::with('batchWorker.batch', 'batchWorker.labourWorker')->where('passport_no', $passportNo)
            ->when($candidate, fn (Builder $q) => $q->whereKeyNot($candidate->id))
            ->when($held, fn (Builder $q) => $q->lockForUpdate())
            ->get()->first(fn (self $other) => ! $other->cameAndLeft());
        if ($other) {
            $batch = $other->batchWorker?->batch;

            return "{$other->name} ({$other->reference_no}) has this passport no. already".($batch ? ", in batch {$batch->batch_no}." : ', and is not in a batch yet.');
        }

        $worker = Worker::notLeft([$passportNo])->first();

        return $worker ? "{$worker['name']} has this passport no. in Labour, still {$worker['still']}." : null;
    }

    /** Whether they were brought in and handed over, and are no longer active in Labour: they can come again. */
    private function cameAndLeft(): bool
    {
        $came = $this->batchWorker;

        return $came?->handed_over_at !== null && $came->labourWorker?->status !== 'active';
    }

    /** The worker who had $passportNo in Labour and has left since: they are coming back. */
    public static function formerWorker(?string $passportNo): ?Worker
    {
        $worker = $passportNo === null || $passportNo === '' ? null
            : Worker::where('passport_no', $passportNo)->where('status', '!=', 'active')->latest('id')->first();

        return $worker && Worker::notLeft([$passportNo])->isEmpty() ? $worker : null;
    }

    /**
     * Added with $details, cleaned and checked, today unless they say when they were received. SKIM gives the reference
     * no. unless they have one.
     *
     * @param  array<string, mixed>  $details
     *
     * @throws ValidationException when someone else added them first (key: form.passport_no)
     */
    public static function register(array $details): self
    {
        return DB::transaction(function () use ($details): self {
            $details['received_at'] ??= today()->toDateString();
            $details['reference_no'] ??= self::nextReferenceNo(substr($details['received_at'], 2, 2));
            if ($problem = self::passportProblem($details['passport_no'], null, held: true)) {
                throw ValidationException::withMessages(['form.passport_no' => $problem]);
            }

            return self::create($details);
        }, attempts: 3);
    }

    /** "BIO-26-10001": the year received, then a running number. Read under a lock, so two staff don't get the same one. */
    private static function nextReferenceNo(string $year): string
    {
        $last = (int) self::where('reference_no', 'like', "BIO-{$year}-%")->lockForUpdate()->max(DB::raw('cast(substr(reference_no, 8) as unsigned)'));

        return sprintf('BIO-%s-%05d', $year, max($last + 1, self::FIRST_NO));
    }

    /** Why the details can't change any more, or null: once the batch is received, they are what was applied for. */
    public function lockedBecause(): ?string
    {
        $batch = $this->batchWorker?->batch;

        return $batch && ! $batch->canChangeWorkers() ? "{$this->name} is in batch {$batch->batch_no}, which is no longer a draft, so their details can't change." : null;
    }

    /**
     * Changed to $details, cleaned and checked. In a draft batch, its copy of them follows, and its tracking log says so;
     * the batch is locked meanwhile, so it can't be received halfway.
     *
     * @param  array<string, mixed>  $details
     * @return ?string why they weren't (the batch was received first, or someone else took the passport no.), or null once they are
     */
    public function changeDetails(array $details, User $by): ?string
    {
        return DB::transaction(function () use ($details, $by): ?string {
            $inBatch = $this->whileHeld();
            $problem = $this->lockedBecause()
                ?? ($details['passport_no'] === $this->passport_no ? null : self::passportProblem($details['passport_no'], $this, held: true));
            if ($problem !== null) {
                return $problem;
            }

            $before = $this->only(['name', 'passport_no']);
            $this->update($inBatch ? array_diff_key($details, array_flip(self::FIXED_IN_BATCH)) : $details);
            if ($inBatch?->fill($this->only(self::COPIED_TO_BATCH))->isDirty()) {
                $inBatch->save();
                VdrLog::event($inBatch->batch, "Details of {$before['name']} ({$before['passport_no']}) changed in Candidates"
                    .($before === $this->only(['name', 'passport_no']) ? '.' : ": now {$this->name} ({$this->passport_no})."), $by->name);
            }

            return null;
        }, attempts: 3);
    }

    /** Taken off the list, while in no batch. @return ?string why they weren't, or null once they are */
    public function remove(): ?string
    {
        return DB::transaction(function (): ?string {
            if ($inBatch = $this->whileHeld()) {
                return "{$this->name} is in batch {$inBatch->batch->batch_no}, so they can't be deleted.";
            }
            $this->delete();

            return null;
        });
    }

    /** This candidate and the batch they are in, if any, locked and read again: their batch worker. */
    private function whileHeld(): ?VdrBatchWorker
    {
        self::whereKey($this->id)->lockForUpdate()->firstOrFail();
        $inBatch = VdrBatchWorker::where('vdr_biodata_id', $this->id)->first();
        $inBatch?->setRelation('batch', VdrBatch::whereKey($inBatch->vdr_batch_id)->lockForUpdate()->firstOrFail());
        $this->refresh()->setRelation('batchWorker', $inBatch);

        return $inBatch;
    }
}
