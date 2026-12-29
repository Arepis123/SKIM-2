<?php

namespace App\Support;

use App\Models\Recruiter;
use App\Models\VdrBatch;
use App\Models\VdrBatchWorker;
use App\Models\VdrWorkorder;
use App\Models\Worker;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The biodata a worker is applied for with, kept on their row in the VDR batch (VdrBatchWorker): its types, and what the
 * legacy "Add Labour in Batch" form held. Workers are meant to come from eBiodata; those of a workorder opened at CLAB's
 * counter are keyed in or uploaded into the draft batch. What a worker must have is said once here (rules()), for all of
 * them. VdrBatch::addWorkers() saves them.
 */
class VdrBiodata
{
    /** What ends the key of a type for Outsource placement: the worker's salary is paid through CLAB's eSalary. */
    private const OUTSOURCE = '_outsource';

    /** The six types in CLAB's VDR Module proposal: three for a workorder for Normal workers, three for an Outsource one (typesFor()). */
    public const TYPES = [
        'clab' => 'CLAB BIO', 'clab_iv' => 'CLAB BIO (IV)', 'own' => 'OWN BIO',
        'clab_outsource' => 'CLAB BIO – Outsource', 'clab_iv_outsource' => 'CLAB BIO (IV) – Outsource', 'own_outsource' => 'OWN BIO – Outsource',
    ];

    public const TYPE_COLORS = [
        'clab' => 'green', 'clab_iv' => 'sky', 'own' => 'yellow',
        'clab_outsource' => 'purple', 'clab_iv_outsource' => 'blue', 'own_outsource' => 'rose',
    ];

    /** Where the biodata came from, whatever the placement (sourceOf()), and what that means. */
    public const SOURCES = [
        'clab' => ['label' => 'CLAB BIO', 'note' => 'Prepared by CLAB.'],
        'clab_iv' => ['label' => 'CLAB BIO (IV)', 'note' => 'Prepared by CLAB, and the contractor has interviewed the worker.'],
        'own' => ['label' => 'OWN BIO', 'note' => 'Prepared by the contractor.'],
    ];

    public const GENDERS = ['M' => 'Male', 'F' => 'Female'];

    /** Source countries CLAB brings construction workers from. */
    public const COUNTRIES = ['Indonesia', 'Bangladesh', 'Nepal', 'Myanmar', 'India', 'Vietnam', 'Pakistan', 'Thailand', 'Sri Lanka'];

    /** What a worker is applied for with, each with its label: a batch worker's columns. Their country is the batch's. */
    public const LABELS = [
        'name' => 'Name', 'passport_no' => 'Passport no.', 'passport_issue_place' => 'Passport place of issue', 'passport_expires_at' => 'Passport expiry',
        'gender' => 'Gender', 'date_of_birth' => 'Date of birth', 'place_of_birth' => 'Place of birth',
        'biodata_type' => 'Biodata type', 'trade' => 'Trade', 'recruiter_id' => 'Recruiter', 'salary' => 'Salary (RM)',
        'home_address' => 'Home address', 'next_of_kin_name' => 'Next of kin', 'next_of_kin_relationship' => 'Relationship',
    ];

    /** What legacy asked for Normal workers and left blank for Outsource ones. So is the recruiter, but not for OWN biodata (needsRecruiter()). */
    private const NEEDED_FOR_NORMAL = ['passport_issue_place', 'salary'];

    // ----- Types -----

    /**
     * The types a worker under $workorder can have.
     *
     * @return array<string, string> of TYPES
     */
    public static function typesFor(VdrWorkorder $workorder): array
    {
        return array_filter(self::TYPES, fn (string $type): bool => self::isOutsource($type) === $workorder->isOutsource(), ARRAY_FILTER_USE_KEY);
    }

    public static function isOutsource(string $type): bool
    {
        return str_ends_with($type, self::OUTSOURCE);
    }

    /** The SOURCES key of $type: whose biodata it is, whatever the placement. */
    public static function sourceOf(string $type): string
    {
        return Str::chopEnd($type, self::OUTSOURCE);
    }

    /**
     * How many of each type there are, as one line: "CLAB BIO 5 · OWN BIO 2", or "No workers yet".
     *
     * @param  iterable<string, int>  $counts  by type
     */
    public static function typeCountsLine(iterable $counts): string
    {
        $counts = collect($counts);

        return collect(self::TYPES)->filter(fn (string $label, string $type): bool => ($counts[$type] ?? 0) > 0)
            ->map(fn (string $label, string $type): string => "{$label} {$counts[$type]}")->join(' · ') ?: 'No workers yet';
    }

    /**
     * The type a file's cell says under $workorder, however it is written ("Own", "CLAB BIO (IV)", "Clab Bio - Outsource"):
     * one without the placement has the workorder's. The cell as it is when it says none.
     */
    public static function typeNamed(string $cell, VdrWorkorder $workorder): string
    {
        $letters = preg_replace('/[^a-z]/', '', strtolower($cell));
        $source = ['own' => 'own', 'clab' => 'clab', 'clabiv' => 'clab_iv'][str_replace(['bio', 'data', 'outsource'], '', $letters)] ?? null;

        return $source === null ? $cell : $source.($workorder->isOutsource() || str_contains($letters, 'outsource') ? self::OUTSOURCE : '');
    }

    // ----- What a worker must have -----

    /**
     * Details as they are saved: trimmed, nothing empty, the passport no. in capitals without spaces.
     *
     * @param  array<string, mixed>  $details  by column (LABELS)
     * @return array<string, ?string>
     */
    public static function cleaned(array $details): array
    {
        $clean = [];
        foreach (array_keys(self::LABELS) as $column) {
            $value = $details[$column] ?? null;
            $value = is_scalar($value) ? trim((string) $value) : '';
            $clean[$column] = $value === '' ? null : $value;
        }
        $clean['name'] = $clean['name'] === null ? null : Str::squish($clean['name']);
        $clean['passport_no'] = Worker::cleanPassportNo($clean['passport_no']);

        return $clean;
    }

    /** Legacy asked for a recruiter for every Normal worker, "own recruitment" being one: here OWN biodata leaves it blank. */
    public static function needsRecruiter(?string $type): bool
    {
        return in_array($type, ['clab', 'clab_iv'], true);
    }

    /** The columns a worker under $workorder must have, each with its label: the recruiter only for CLAB's biodata. */
    public static function neededFor(VdrWorkorder $workorder): array
    {
        return Arr::only(self::LABELS, ['name', 'passport_no', 'passport_expires_at', 'gender', 'date_of_birth', 'place_of_birth', 'biodata_type', 'trade',
            ...($workorder->isOutsource() ? [] : self::NEEDED_FOR_NORMAL)]);
    }

    /**
     * What a worker's details (cleaned()) must be in $batch, by column: a new worker's, or $worker's as changed. A new
     * one's passport must still be valid.
     *
     * @param  array<string, ?string>  $details
     * @return array<string, list<mixed>>
     */
    public static function rules(VdrBatch $batch, array $details, ?VdrBatchWorker $worker = null): array
    {
        $needed = self::neededFor($batch->workorder) + (self::needsRecruiter($details['biodata_type'] ?? null) ? ['recruiter_id' => true] : []);
        $date = 'date_format:Y-m-d';

        return collect([
            'name' => ['string', 'max:120'],
            'passport_no' => ['string', 'max:20', function (string $attribute, mixed $value, Closure $fail) use ($worker): void {
                if ($problem = VdrBatchWorker::passportProblem((string) $value, $worker)) {
                    $fail($problem);
                }
            }],
            'passport_issue_place' => ['string', 'max:120'],
            'passport_expires_at' => [$date, ...($worker ? [] : ['after:today'])],
            'gender' => [Rule::in(array_keys(self::GENDERS))],
            'date_of_birth' => [$date, 'before_or_equal:'.today()->subYears(18)->toDateString()],
            'place_of_birth' => ['string', 'max:120'],
            'biodata_type' => [Rule::in(array_keys(self::typesFor($batch->workorder)))],
            'trade' => [Rule::in(array_keys(OptionLists::codes('work-trades', $worker?->trade)))],
            'recruiter_id' => [Rule::in(self::recruiters($worker))],
            'salary' => ['numeric', 'min:0', 'max:99999'],
            'home_address' => ['string', 'max:255'],
            'next_of_kin_name' => ['string', 'max:120'],
            'next_of_kin_relationship' => ['string', 'max:40'],
        ])->map(fn (array $rules, string $column): array => ['bail', isset($needed[$column]) ? 'required' : 'nullable', ...$rules])->all();
    }

    /** @return list<int> those offered: shown ones, and $worker's own */
    private static function recruiters(?VdrBatchWorker $worker): array
    {
        return Recruiter::where('is_active', true)->orWhere('id', $worker?->recruiter_id)->pluck('id')->all();
    }

    /** @return array<string, string> by "column.rule" */
    public static function messages(VdrBatch $batch): array
    {
        return [
            'passport_expires_at.after' => 'The passport has expired.',
            'date_of_birth.before_or_equal' => 'The worker must be at least 18 years old.',
            'biodata_type.in' => 'Under this workorder the biodata type is '.Arr::join(self::typesFor($batch->workorder), ', ', ' or ').'.',
            'gender.in' => 'Gender is Male or Female.',
            'trade.in' => 'Choose a trade from the work trades list.',
            'recruiter_id.required' => 'CLAB BIO and CLAB BIO (IV) need their recruiter.',
            'recruiter_id.in' => 'Choose a recruiter from the list.',
        ] + collect(['passport_expires_at', 'date_of_birth'])
            ->mapWithKeys(fn (string $column): array => ["{$column}.date_format" => self::LABELS[$column].' must be a date, such as 31/12/1995.'])->all();
    }

    /** The worker who had $passportNo in Labour and has left since: they are coming back. */
    public static function formerWorker(?string $passportNo): ?Worker
    {
        $worker = $passportNo === null || $passportNo === '' ? null
            : Worker::where('passport_no', $passportNo)->where('status', '!=', 'active')->latest('id')->first();

        return $worker && Worker::notLeft([$passportNo])->isEmpty() ? $worker : null;
    }
}
