<?php

namespace App\Livewire\Labour;

use App\Livewire\Concerns\ConfirmsChanges;
use App\Models\Recruiter;
use App\Models\Worker;
use App\Support\OptionLists;
use App\Support\PhoneNumber;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Labour > All labours > Labour details > Edit (/labour/workers/{worker}/edit): the worker's details, one card per
 * section (the legacy form's "Update"). Actions > Edit worker on the details page opens it at the first card of the
 * tab being looked at (?section=).
 * Only the sections changed are checked and saved, so a legacy record with gaps in one section can still be
 * corrected in another. A passport or permit typed over is a mistake put right; a new one is added with its button
 * (NEW_ENTRIES), and the one it replaces is kept among the past ones. The employer changes only by local transfer, and the movement status only through Change status.
 * Save changes lists every change to confirm first, and leaving with changes not saved asks first (ConfirmsChanges).
 */
#[Layout('layouts.app')]
class EditWorker extends Component
{
    use ConfirmsChanges;

    /** Editable sections, in page order: title, the details tab it is shown on, and the worker fields it edits. */
    public const SECTIONS = [
        'personal' => ['title' => 'Personal details', 'tab' => 'biodata', 'fields' => ['name', 'gender', 'date_of_birth', 'place_of_birth', 'nationality', 'phone', 'email', 'address_line1', 'address_line2', 'address_line3', 'postcode', 'state', 'home_address']],
        'passport' => ['title' => 'Passport and permit', 'tab' => 'biodata', 'fields' => ['passport_no', 'passport_issue_place', 'passport_expires_at', 'new_passport', 'old_passport_no', 'permit_no', 'permit_expires_at', 'new_permit', 'entered_at']],
        'kin' => ['title' => 'Next of kin', 'tab' => 'biodata', 'fields' => ['next_of_kin_name', 'next_of_kin_relationship', 'next_of_kin_phone']],
        'bank' => ['title' => 'Bank and contributions', 'tab' => 'biodata', 'fields' => ['bank_accounts', 'bank_draft_no', 'socso_no', 'kwsp_no']],
        'skill' => ['title' => 'Trade and skill', 'tab' => 'skill', 'fields' => ['work_trades']],
        'green_card' => ['title' => 'CIDB Green Card', 'tab' => 'skill', 'fields' => ['green_card_expires_at']],
        'employment' => ['title' => 'Current employment', 'tab' => 'employment', 'fields' => ['type', 'contract_expires_at', 'salary', 'recruiter_id', 'person_in_charge', 'jtk_submitted', 'jtk_reference_no']],
    ];

    /** Field labels, shared by the form and its validation messages. */
    public const LABELS = [
        'name' => 'Name', 'gender' => 'Gender', 'date_of_birth' => 'Date of birth', 'place_of_birth' => 'Place of birth',
        'nationality' => 'Nationality', 'phone' => 'Phone', 'email' => 'Email', 'address_line1' => 'Address line 1', 'address_line2' => 'Address line 2',
        'address_line3' => 'Address line 3', 'postcode' => 'Postcode', 'state' => 'State', 'home_address' => 'Home address',
        'passport_no' => 'Passport no.', 'old_passport_no' => 'Old passport no.', 'passport_issue_place' => 'Place of issue',
        'passport_expires_at' => 'Passport expiry', 'permit_no' => 'Permit no. (PLKS)', 'permit_expires_at' => 'Permit expiry',
        'entered_at' => 'Date of entry',
        'next_of_kin_name' => 'Name', 'next_of_kin_relationship' => 'Relationship', 'next_of_kin_phone' => 'Phone',
        'bank_accounts' => 'Bank accounts', 'bank_draft_no' => 'Bank draft', 'socso_no' => 'SOCSO', 'kwsp_no' => 'EPF',
        'work_trades' => 'Work trades',
        'green_card_expires_at' => 'Expiry',
        'type' => 'Worker type', 'contract_expires_at' => 'Contract expiry', 'salary' => 'Salary (RM)', 'recruiter_id' => 'Recruiter',
        'person_in_charge' => 'Person in charge (CLAB)', 'jtk_submitted' => 'Submitted to JTK', 'jtk_reference_no' => 'JTK reference no.',
    ];

    /**
     * Fields kept as rows of their own, any number per worker: the relation they are in, the method that saves them,
     * the row key's prefix, what one row is called, the field that names a row, each row's fields with their labels,
     * and those saved in capitals. A trade has its skill certificate (SKK) once accredited.
     */
    public const ROWS = [
        'work_trades' => [
            'relation' => 'trades', 'save' => 'setTrades', 'prefix' => 't', 'item' => 'Trade', 'name' => 'code',
            'labels' => ['code' => 'Trade', 'accredited_at' => 'Date accredited', 'certificate_no' => 'Certificate no.'],
            'codes' => ['code', 'certificate_no'],
        ],
        'bank_accounts' => [
            'relation' => 'bankAccounts', 'save' => 'setBankAccounts', 'prefix' => 'a', 'item' => 'Account', 'name' => 'bank_name',
            'labels' => ['bank_name' => 'Bank', 'account_no' => 'Account no.', 'holder_name' => 'Account holder'],
            'codes' => [],
        ],
    ];

    /**
     * New passport, New permit: added with its button, one at a time, as a row like a trade's (a list of at most one,
     * key + id null + its fields). Saved as the worker's own passport or permit, with the one it replaces kept among the
     * past ones (Worker::replacing) and, for a passport, moved to Old passport no. A new permit's no. left blank is the
     * same no. as now. Each has what one is called, its fields with their labels, and those saved in capitals.
     */
    public const NEW_ENTRIES = [
        'new_passport' => [
            'item' => 'New passport', 'labels' => ['passport_no' => 'New passport no.', 'issue_place' => 'Place of issue', 'expires_at' => 'Passport expiry', 'reason' => 'Reason for change'],
            'codes' => ['passport_no'],
        ],
        'new_permit' => [
            'item' => 'New permit', 'labels' => ['permit_no' => 'New permit no. (PLKS)', 'expires_at' => 'Permit expiry'],
            'codes' => ['permit_no'],
        ],
    ];

    /** Fields saved in capitals, and those of them saved without spaces too (Worker::cleanPassportNo()). */
    private const CODES = ['passport_no', 'old_passport_no', 'permit_no', 'jtk_reference_no'];

    private const PASSPORT_NOS = ['passport_no', 'old_passport_no'];

    private const PHONES = ['phone', 'next_of_kin_phone'];

    public Worker $worker;

    /** The section the page was opened at (a SECTIONS key), or '' for the top. */
    #[Locked]
    public string $focus = '';

    /**
     * Worker field => value, and the trades and bank accounts as rows (ROWS): key (prefix + id, or "n" + random for one
     * added here), id, and the row's fields.
     *
     * @var array<string, mixed>
     */
    public array $form = [];

    public function mount(Worker $worker): void
    {
        $this->worker = $worker->load('contractor');
        $section = (string) request()->query('section');
        $this->focus = isset(self::SECTIONS[$section]) ? $section : '';
        $this->form = $this->current();
    }

    /** @return array<string, mixed> every editable field as it is on the worker's record, in the form's shape */
    private function current(): array
    {
        return collect(self::SECTIONS)->pluck('fields')->flatten()->mapWithKeys(function (string $field) {
            if (isset(self::ROWS[$field])) {
                return [$field => $this->savedRows($field)];
            }
            if (isset(self::NEW_ENTRIES[$field])) {
                return [$field => []];
            }

            $value = $this->worker->{$field};

            return [$field => match (true) {
                $value instanceof CarbonInterface => $value->toDateString(),
                is_bool($value) => $value,
                default => (string) $value,
            }];
        })->all();
    }

    /**
     * Values as they are saved: trimmed, blanks as null, codes in capitals (a passport no. without spaces), phone numbers
     * international, trades and bank accounts by row (rows).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function normalized(array $values): array
    {
        return collect($values)->map(function (mixed $value, string $field) {
            if (isset(self::ROWS[$field])) {
                return $this->rows($field, $value);
            }
            if (isset(self::NEW_ENTRIES[$field])) {
                return $this->newEntry($field, $value);
            }

            $value = self::cleaned($value, in_array($field, self::CODES, true));

            return match (true) {
                ! is_string($value) => $value,
                in_array($field, self::PASSPORT_NOS, true) => Worker::cleanPassportNo($value),
                in_array($field, self::PHONES, true) => $this->international($field, $value),
                default => $value,
            };
        })->all();
    }

    /**
     * A ROWS field's rows on record, in the form's shape.
     *
     * @return list<array<string, mixed>>
     */
    private function savedRows(string $field): array
    {
        $meta = self::ROWS[$field];

        return $this->worker->{$meta['relation']}->map(fn (Model $record) => ['key' => $meta['prefix'].$record->id, 'id' => $record->id]
            + collect($meta['labels'])->map(fn (string $label, string $column) => $record->{$column} instanceof CarbonInterface
                ? $record->{$column}->toDateString() : (string) $record->{$column})->all())->values()->all();
    }

    /**
     * A ROWS field's rows as saved, by row key: trimmed, blanks as null, codes in capitals. A row added and left blank
     * doesn't count.
     *
     * @return array<string, array<string, ?string>>
     */
    private function rows(string $field, mixed $rows): array
    {
        $meta = self::ROWS[$field];
        $onRecord = collect($this->savedRows($field))->pluck('key')->all();

        return collect(is_array($rows) ? $rows : [])
            ->filter(fn ($row) => is_array($row) && is_string($row['key'] ?? null))
            ->mapWithKeys(fn (array $row) => [$row['key'] => collect($meta['labels'])
                ->map(fn (string $label, string $column) => self::cleaned($row[$column] ?? null, in_array($column, $meta['codes'], true)))->all()])
            ->reject(fn (array $row, string $key) => ! in_array($key, $onRecord, true) && array_filter($row) === [])
            ->sortKeys()
            ->all();
    }

    /**
     * A new passport or permit (NEW_ENTRIES) as saved: trimmed, blanks as null, codes in capitals; null if none was
     * added, or one was added and left blank.
     *
     * @return array<string, ?string>|null
     */
    private function newEntry(string $field, mixed $rows): ?array
    {
        $meta = self::NEW_ENTRIES[$field];
        $row = is_array($rows) && is_array($rows[0] ?? null) ? $rows[0] : [];
        $entry = collect($meta['labels'])->map(function (string $label, string $column) use ($row, $meta) {
            $value = self::cleaned($row[$column] ?? null, in_array($column, $meta['codes'], true));

            return is_string($value) && in_array($column, self::PASSPORT_NOS, true) ? Worker::cleanPassportNo($value) : $value;
        })->all();

        return array_filter($entry) === [] ? null : $entry;
    }

    /** A passport or permit as one line in the list to confirm: "E2087904 · Pematang Siantar · 11 Jan 2033". */
    private function entrySummary(array $values): ?string
    {
        return collect($values)->filter()
            ->map(fn (string $value) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? Carbon::createFromFormat('Y-m-d', $value)->format('d M Y') : $value)
            ->join(' · ') ?: null;
    }

    /**
     * A phone number in the international form flux:phone gives. Written the local way, the worker's is Malaysian; their
     * next of kin's is from the worker's home country unless it is shaped like a Malaysian mobile (PhoneNumber::nextOfKin).
     */
    private function international(string $field, string $number): string
    {
        return $field === 'next_of_kin_phone'
            ? PhoneNumber::nextOfKin($number, $this->worker->nationality)
            : PhoneNumber::international($number);
    }

    /** Whether a field's two values are the same once saved: a switch never set counts as off, 1800 as 1800.00. */
    private function same(string $field, mixed $before, mixed $after): bool
    {
        return match (true) {
            is_bool($before) || is_bool($after) => (bool) $before === (bool) $after,
            $field === 'salary' && is_numeric($before) && is_numeric($after) => (float) $before === (float) $after,
            default => $before === $after,
        };
    }

    /** @return list<string> the sections with a field changed on the form */
    protected function changedSections(): array
    {
        $saved = $this->normalized($this->current());
        $form = $this->normalized(Arr::only($this->form, array_keys($saved)));

        return collect(self::SECTIONS)
            ->filter(fn (array $section) => collect($section['fields'])->contains(fn (string $field) => ! $this->same($field, $saved[$field], $form[$field] ?? null)))
            ->keys()->all();
    }

    /**
     * The changed sections' fields as Save changes stores them, with what follows from them: a new passport added moves
     * the one now (as corrected) to Old passport no. (the legacy "Update Passport"); not submitted to JTK clears its
     * reference no.
     *
     * @param  list<string>  $sections
     * @return array<string, mixed>
     */
    private function pending(array $sections): array
    {
        $fields = collect($sections)->flatMap(fn (string $section) => self::SECTIONS[$section]['fields'])->all();
        $values = $this->normalized(Arr::only($this->form, $fields));
        $saved = $this->normalized($this->current());

        if (($values['new_passport'] ?? null) !== null) {
            $values['old_passport_no'] = $values['passport_no'];
        }
        if (in_array('employment', $sections, true) && ! ($values['jtk_submitted'] ?? false)) {
            $values['jtk_reference_no'] = null;
        }

        return $values;
    }

    /**
     * What Save changes will change, by section, as shown in the list to confirm. A change that follows from another
     * says why, in place of an Undo.
     *
     * @return array<string, array{title: string, changes: array<string, array{label: string, before: ?string, after: ?string, follows: ?string}>}>
     */
    #[Computed]
    public function changeList(): array
    {
        $sections = $this->changedSections();
        $pending = $this->pending($sections);
        $saved = $this->normalized($this->current());
        $form = $this->normalized(Arr::only($this->form, array_keys($saved)));
        $follows = ['old_passport_no' => 'The previous passport no.', 'jtk_reference_no' => 'Not submitted to JTK.'];

        return collect($sections)->mapWithKeys(fn (string $section) => [$section => [
            'title' => self::SECTIONS[$section]['title'],
            'changes' => collect(self::SECTIONS[$section]['fields'])
                ->reject(fn (string $field) => $this->same($field, $saved[$field], $pending[$field] ?? null))
                ->flatMap(fn (string $field) => match (true) {
                    isset(self::ROWS[$field]) => $this->rowChanges($field, $saved[$field], $pending[$field] ?? []),
                    isset(self::NEW_ENTRIES[$field]) => [$field => [
                        'label' => self::NEW_ENTRIES[$field]['item'],
                        'before' => $this->entrySummary($field === 'new_passport'
                            ? Arr::only($pending, ['passport_no', 'passport_issue_place', 'passport_expires_at'])
                            : Arr::only($pending, ['permit_no', 'permit_expires_at'])),
                        'after' => $this->entrySummary($field === 'new_permit' && $pending[$field]['permit_no'] === null
                            ? ['permit_no' => $pending['permit_no']] + $pending[$field] : $pending[$field]),
                        'follows' => null,
                    ]],
                    default => [$field => [
                        'label' => self::LABELS[$field],
                        'before' => $this->shown($field, $saved[$field]),
                        'after' => $this->shown($field, $pending[$field] ?? null),
                        'follows' => $this->same($field, $saved[$field], $form[$field] ?? null) ? $follows[$field] ?? null : null,
                    ]],
                })->all(),
        ]])->all();
    }

    /**
     * A ROWS field's rows added, removed or changed, in the page's order: those on record, then those added here. A
     * change to one on record is named by it ("GW · Date accredited", "Maybank · Account no.").
     *
     * @param  array<string, array<string, ?string>>  $saved
     * @param  array<string, array<string, ?string>>  $form
     * @return array<string, array{label: string, before: ?string, after: ?string, follows: null}>
     */
    private function rowChanges(string $field, array $saved, array $form): array
    {
        $meta = self::ROWS[$field];
        $value = fn (string $column, ?string $value) => match (true) {
            $value === null => null,
            $field === 'work_trades' && $column === 'code' => Worker::tradeLabels([$value])[0],
            str_ends_with($column, '_at') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 => Carbon::createFromFormat('Y-m-d', $value)->format('d M Y'),
            default => $value,
        };
        $summary = fn (array $row) => collect($meta['labels'])->keys()->map(fn (string $column) => $value($column, $row[$column]))->filter()->join(' · ') ?: null;
        $keys = collect($this->savedRows($field))->pluck('key')
            ->concat(collect($this->form[$field] ?? [])->filter(fn ($row) => is_array($row))->pluck('key'))->unique();
        $changes = [];

        foreach ($keys as $key) {
            if (isset($saved[$key]) && ! isset($form[$key])) {
                $changes["{$field}.{$key}"] = ['label' => "{$meta['item']} removed", 'before' => $summary($saved[$key]), 'after' => null, 'follows' => null];
            } elseif (isset($saved[$key])) {
                foreach ($meta['labels'] as $column => $label) {
                    if ($saved[$key][$column] !== $form[$key][$column]) {
                        $changes["{$field}.{$key}.{$column}"] = [
                            'label' => ($saved[$key][$meta['name']] ?? $meta['item']).' · '.$label,
                            'before' => $value($column, $saved[$key][$column]), 'after' => $value($column, $form[$key][$column]), 'follows' => null,
                        ];
                    }
                }
            } elseif (isset($form[$key])) {
                $changes["{$field}.{$key}"] = ['label' => "{$meta['item']} added", 'before' => null, 'after' => $summary($form[$key]), 'follows' => null];
            }
        }

        return $changes;
    }

    /** A value as people read it: dates as 12 Mar 2026, codes with their names, switches as Yes or No. */
    private function shown(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        $value = (string) $value;

        return match (true) {
            $field === 'gender' => Worker::GENDERS[$value] ?? $value,
            $field === 'type' => Worker::TYPES[$value] ?? $value,
            $field === 'recruiter_id' => Recruiter::find($value)?->optionLabel() ?? $value,
            $field === 'salary' && is_numeric($value) => number_format((float) $value, 2),
            $this->worker->hasCast($field, 'date') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 => Carbon::createFromFormat('Y-m-d', $value)->format('d M Y'),
            default => $value,
        };
    }

    /** Validation rules for one section. */
    private function sectionRules(string $section): array
    {
        $id = $this->worker->id;
        $text = ['nullable', 'string', 'max:120'];
        $date = ['nullable', 'date'];

        return match ($section) {
            'personal' => [
                'form.name' => ['required', 'string', 'max:120'],
                'form.gender' => ['required', Rule::in(array_keys(Worker::GENDERS))],
                'form.date_of_birth' => ['required', 'date', 'before_or_equal:'.today()->subYears(18)->toDateString()],
                'form.place_of_birth' => $text,
                'form.nationality' => ['required', Rule::in(OptionLists::values('nationalities', $this->worker->nationality))],
                'form.phone' => ['nullable', 'string', 'regex:'.PhoneNumber::INTERNATIONAL],
                'form.email' => ['nullable', 'email', 'max:255'],
                'form.address_line1' => $text, 'form.address_line2' => $text, 'form.address_line3' => $text,
                'form.postcode' => ['nullable', 'digits:5'],
                'form.state' => ['nullable', Rule::in(Worker::STATES)],
                'form.home_address' => ['nullable', 'string', 'max:255'],
            ],
            'passport' => [
                'form.passport_no' => ['required', 'string', 'max:20', ...($this->form['passport_no'] === $this->worker->passport_no ? []
                    : [$this->worker->passportOfNoOneElse($this->worker->missedOldRecords((string) $this->form['passport_no'], Arr::only($this->form, ['nationality', 'date_of_birth'])))])],
                'form.old_passport_no' => ['nullable', 'string', 'max:20'],
                'form.passport_issue_place' => $text,
                'form.passport_expires_at' => ['required', 'date'],
                'form.permit_no' => ['nullable', 'string', 'regex:'.Worker::PERMIT_NO_PATTERN, Rule::unique('workers', 'permit_no')->ignore($id)],
                'form.permit_expires_at' => [...$date, 'before_or_equal:'.Worker::latestPermitExpiry($this->worker->permit_expires_at)->toDateString()],
                'form.entered_at' => ['nullable', 'date', 'before_or_equal:today'],
                'form.new_passport' => ['array', 'max:1'],
                'form.new_passport.*.passport_no' => ['required', 'string', 'max:20', $this->worker->passportOfNoOneElse(),
                    Rule::notIn(array_filter([$this->worker->passport_no, $this->form['passport_no']]))],
                'form.new_passport.*.issue_place' => $text,
                'form.new_passport.*.expires_at' => ['required', 'date', 'after:today'],
                'form.new_passport.*.reason' => $text,
                'form.new_permit' => ['array', 'max:1'],
                'form.new_permit.*.permit_no' => ['nullable', 'string', 'regex:'.Worker::PERMIT_NO_PATTERN, Rule::unique('workers', 'permit_no')->ignore($id)],
                'form.new_permit.*.expires_at' => ['required', 'date', ...($this->permitNow() ? ['after:'.$this->permitNow()->toDateString()] : []),
                    'before_or_equal:'.Worker::latestPermitExpiry($this->permitNow())->toDateString()],
            ],
            'kin' => [
                'form.next_of_kin_name' => $text, 'form.next_of_kin_relationship' => ['nullable', 'string', 'max:40'],
                'form.next_of_kin_phone' => ['nullable', 'string', 'regex:'.PhoneNumber::INTERNATIONAL],
            ],
            'bank' => [
                'form.bank_accounts' => ['array'],
                'form.bank_accounts.*.bank_name' => ['required', Rule::in(OptionLists::values('banks', $this->worker->bankAccounts->pluck('bank_name')->all()))],
                'form.bank_accounts.*.account_no' => ['required', 'string', 'max:30', 'distinct:ignore_case'],
                'form.bank_accounts.*.holder_name' => $text,
                'form.bank_draft_no' => ['nullable', 'string', 'max:30'], 'form.socso_no' => ['nullable', 'string', 'max:30'],
                'form.kwsp_no' => ['nullable', 'string', 'max:30'],
            ],
            'skill' => [
                'form.work_trades' => ['array'],
                'form.work_trades.*.code' => ['required', 'string', 'distinct:ignore_case', Rule::in(array_keys(OptionLists::codes('work-trades', $this->worker->tradeCodes())))],
                'form.work_trades.*.accredited_at' => ['nullable', 'date', 'before_or_equal:today', 'required_with:form.work_trades.*.certificate_no'],
                'form.work_trades.*.certificate_no' => ['nullable', 'string', 'max:40', 'required_with:form.work_trades.*.accredited_at'],
            ],
            'green_card' => [
                'form.green_card_expires_at' => ['nullable', 'date'],
            ],
            'employment' => [
                'form.type' => ['required', Rule::in(array_keys(Worker::TYPES))],
                'form.contract_expires_at' => $date,
                'form.salary' => ['nullable', 'numeric', 'min:0', 'max:99999'],
                'form.recruiter_id' => ['nullable', Rule::exists('recruiters', 'id')->where(fn ($q) => $q->where('is_active', true)->orWhere('id', $this->worker->recruiter_id))], 'form.person_in_charge' => $text,
                'form.jtk_submitted' => ['boolean'],
                'form.jtk_reference_no' => ['nullable', 'string', 'max:40', 'required_if:form.jtk_submitted,true'],
            ],
            default => [],
        };
    }

    /** The permit expiry a new permit follows: the one on the form if it is a date (corrected, perhaps), or on record. */
    private function permitNow(): ?CarbonInterface
    {
        $typed = (string) ($this->form['permit_expires_at'] ?? '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $typed) === 1 ? Carbon::createFromFormat('Y-m-d', $typed)->startOfDay() : $this->worker->permit_expires_at;
    }

    /**
     * The sections changed, checked. A trade, bank account, new passport or new permit row added and left blank is
     * dropped first: it isn't a change.
     *
     * @param  list<string>  $sections
     */
    protected function validateSections(array $sections): void
    {
        $fields = collect($sections)->flatMap(fn (string $section) => self::SECTIONS[$section]['fields'] ?? [])->all();
        foreach (array_intersect(array_keys(self::ROWS), $fields) as $field) {
            $kept = array_keys($this->rows($field, $this->form[$field] ?? []));
            $this->form[$field] = collect($this->form[$field] ?? [])
                ->filter(fn ($row) => is_array($row) && in_array($row['key'] ?? null, $kept, true))->values()->all();
        }

        foreach (array_intersect(array_keys(self::NEW_ENTRIES), $fields) as $field) {
            $entry = $this->newEntry($field, $this->form[$field] ?? []);
            $this->form[$field] = $entry === null ? [] : [[...$this->form[$field][0], ...$entry]];
        }

        // A passport no. typed with a space, or in small letters, is checked as it is saved
        foreach (array_intersect(self::PASSPORT_NOS, $fields) as $field) {
            $this->form[$field] = is_string($this->form[$field] ?? null) ? (string) Worker::cleanPassportNo($this->form[$field]) : '';
        }

        // A number typed the local way, or kept so from before, is checked as flux:phone would give it
        foreach (array_intersect(self::PHONES, $fields) as $field) {
            if (is_string($this->form[$field] ?? null)) {
                $this->form[$field] = $this->international($field, $this->form[$field]);
            }
        }

        $attributes = collect(self::LABELS)->mapWithKeys(fn ($label, $f) => ["form.{$f}" => lcfirst($label)])
            ->merge(collect([...self::ROWS, ...self::NEW_ENTRIES])->flatMap(fn (array $meta, string $field) => collect($meta['labels'])
                ->mapWithKeys(fn (string $label, string $column) => ["form.{$field}.*.{$column}" => lcfirst($label)])))
            ->all();
        $latestNewPermit = Worker::latestPermitExpiry($this->permitNow())->format('d M Y');
        $this->validate(collect($sections)->flatMap(fn (string $section) => $this->sectionRules($section))->all(), [
            'form.date_of_birth.before_or_equal' => 'The worker must be at least 18 years old.',
            'form.permit_no.regex' => Worker::PERMIT_NO_MESSAGE,
            'form.permit_expires_at.before_or_equal' => 'A work permit lasts a year: the permit expiry can be at most '.Worker::latestPermitExpiry($this->worker->permit_expires_at)->format('d M Y').'.',
            'form.jtk_reference_no.required_if' => 'Enter the JTK reference no. once submitted.',
            'form.phone.regex' => PhoneNumber::MESSAGE,
            'form.next_of_kin_phone.regex' => PhoneNumber::MESSAGE_WITH_COUNTRY,
            'form.work_trades.*.code.distinct' => 'This trade is in another row too.',
            'form.bank_accounts.*.account_no.distinct' => 'This account no. is in another row too.',
            'form.new_passport.*.passport_no.not_in' => 'That is the passport now. To correct it, type over Passport no. above.',
            'form.new_passport.*.expires_at.after' => 'The new passport must not have expired.',
            'form.new_permit.*.permit_no.regex' => Worker::PERMIT_NO_MESSAGE,
            'form.new_permit.*.expires_at.after' => 'The new permit must expire after the one now.',
            'form.new_permit.*.expires_at.before_or_equal' => "A work permit lasts a year: the new permit can expire at most {$latestNewPermit}.",
        ], $attributes);
    }

    /**
     * One change put back as it is on the worker's record: a field, a row's field ("work_trades.t12.certificate_no"),
     * or a whole row ("bank_accounts.a12" comes back if removed; "bank_accounts.n…", added here, goes).
     */
    protected function revert(string $key): void
    {
        $saved = $this->current();
        if (array_key_exists($key, $saved)) {
            $this->form[$key] = $saved[$key];

            return;
        }
        if (preg_match('/^(\w+)\.(\w+)(?:\.(\w+))?$/', $key, $match) !== 1 || ! isset(self::ROWS[$match[1]])) {
            return;
        }

        [$field, $rowKey, $column] = [$match[1], $match[2], $match[3] ?? null];
        $savedRows = collect($saved[$field])->keyBy('key');
        $rows = collect($this->form[$field] ?? [])->filter(fn ($row) => is_array($row) && is_string($row['key'] ?? null))->keyBy('key');

        if ($column !== null) {
            if ($savedRows->has($rowKey) && $rows->has($rowKey) && isset(self::ROWS[$field]['labels'][$column])) {
                $rows[$rowKey] = [...$rows[$rowKey], $column => $savedRows[$rowKey][$column]];
            }
        } elseif ($savedRows->has($rowKey)) {
            $rows[$rowKey] = $savedRows[$rowKey];
        } else {
            $rows->forget($rowKey);
        }

        // The rows on record in their order, then those added here
        $this->form[$field] = $savedRows->keys()->filter(fn (string $k) => $rows->has($k))->map(fn (string $k) => $rows[$k])
            ->concat($rows->reject(fn ($row, string $k) => $savedRows->has($k)))->values()->all();
    }

    /** Add trade, Add account: a blank row for a ROWS field. New passport, New permit: its row, if not added yet. */
    public function addRow(string $field): void
    {
        $meta = self::ROWS[$field] ?? self::NEW_ENTRIES[$field] ?? null;
        if ($meta === null || (isset(self::NEW_ENTRIES[$field]) && ! empty($this->form[$field]))) {
            return;
        }

        $this->form[$field][] = ['key' => 'n'.Str::lower(Str::random(8)), 'id' => null] + array_fill_keys(array_keys($meta['labels']), '');
    }

    public function removeRow(string $field, string $key): void
    {
        if (isset(self::ROWS[$field]) || isset(self::NEW_ENTRIES[$field])) {
            $this->form[$field] = collect($this->form[$field] ?? [])->reject(fn ($row) => is_array($row) && ($row['key'] ?? null) === $key)->values()->all();
            $this->resetValidation();
        }
    }

    /** Saves the changes confirmed. */
    public function submit(): void
    {
        $sections = $this->changedSections();
        if (! $sections) {
            $this->backToRecord('Nothing changed.');

            return;
        }

        $this->validateConfirmed($sections);
        $values = $this->pending($sections);
        DB::transaction(function () use ($values): void {
            $this->worker->correctDetails(Arr::except($values, [...array_keys(self::ROWS), ...array_keys(self::NEW_ENTRIES)]));
            foreach (array_intersect_key(self::ROWS, $values) as $field => $meta) {
                $this->worker->{$meta['save']}(array_values($values[$field]));
            }
            if ($replacement = $this->replacement($values)) {
                Worker::replacing('Added in Edit Worker', fn () => $this->worker->update($replacement), $values['new_passport']['reason'] ?? null);
            }
        });

        $titles = collect($sections)->map(fn (string $section) => self::SECTIONS[$section]['title']);
        $this->backToRecord(
            $titles->count() === 1 ? "{$titles[0]} updated." : $titles->count().' sections updated: '.$titles->join(', ').'.',
            $this->focus ?: $sections[0],
        );
    }

    /**
     * The worker's fields a new passport or permit added sets, once the mistakes typed over are put right. A new permit's
     * no. left blank is the same no. as now.
     *
     * @param  array<string, mixed>  $values  as pending() gives them
     * @return array<string, mixed>
     */
    private function replacement(array $values): array
    {
        $passport = $values['new_passport'] ?? null;
        $permit = $values['new_permit'] ?? null;

        return ($passport ? ['passport_no' => $passport['passport_no'], 'passport_issue_place' => $passport['issue_place'], 'passport_expires_at' => $passport['expires_at']] : [])
            + ($permit ? ['permit_no' => $permit['permit_no'] ?? $this->worker->permit_no, 'permit_expires_at' => $permit['expires_at']] : []);
    }

    /** Back to the details page, on the tab showing $section (or where the page was opened from). */
    protected function backToRecord(string $toast, ?string $section = null): void
    {
        $this->leaveFor($this->backUrl($section ?? $this->focus), $toast);
    }

    public function backUrl(?string $section = null): string
    {
        $tab = self::SECTIONS[$section ?? $this->focus]['tab'] ?? null;

        return route('labour.workers.show', $tab ? ['worker' => $this->worker, 'tab' => $tab] : $this->worker);
    }

    /** Recruiters to choose from, by name: shown ones, and the worker's own. */
    public function recruiterOptions(): Collection
    {
        return Recruiter::where('is_active', true)->orWhere('id', $this->worker->recruiter_id)->orderBy('name')->get();
    }

    public function render()
    {
        // The record's values: the page compares the form with them to know if leaving loses changes.
        return view('livewire.labour.edit-worker', ['saved' => $this->current()])->title('Edit '.$this->worker->name);
    }
}
