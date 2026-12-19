<?php

namespace App\Livewire\Contractors;

use App\Livewire\Concerns\ConfirmsChanges;
use App\Models\Contractor;
use App\Models\Director;
use App\Models\Worker;
use App\Support\PhoneNumber;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Contractor > All contractors > Contractor details > Edit (/contractors/{contractor}/edit): what the Overview shows,
 * the company and its directors, one card per section. The CLAB ID isn't edited, and CLAB's own record has no edit
 * page. Contractor details come from e-CLAB; later the two will keep each other up to date through e-CLAB's API.
 * Only the sections changed are checked and saved. Save changes lists every change to confirm first, and leaving with
 * changes not saved asks first (ConfirmsChanges).
 */
#[Layout('layouts.app')]
class EditContractor extends Component
{
    use ConfirmsChanges;

    /** Editable sections, in page order: title and the contractor fields each edits (directors are rows of their own). */
    public const SECTIONS = [
        'company' => ['title' => 'Company', 'fields' => ['name', 'ssm_no', 'email', 'pic_name', 'phone']],
        'address' => ['title' => 'Address', 'fields' => ['address_line_1', 'address_line_2', 'postcode', 'hq_city', 'state']],
        'cidb' => ['title' => 'CIDB', 'fields' => ['cidb_grade', 'cidb_specializations']],
        'directors' => ['title' => 'Directors', 'fields' => []],
    ];

    /** Field labels, shared by the form, the list to confirm and validation messages. */
    public const LABELS = [
        'name' => 'Company name', 'ssm_no' => 'SSM no.', 'email' => 'Email', 'pic_name' => 'Person in charge', 'phone' => 'PIC phone',
        'address_line_1' => 'Address line 1', 'address_line_2' => 'Address line 2', 'postcode' => 'Postcode', 'hq_city' => 'City', 'state' => 'State',
        'cidb_grade' => 'CIDB grade', 'cidb_specializations' => 'Specializations',
    ];

    /** A director's fields: SSM gives the name and IC no.; the phone and email are optional. */
    public const DIRECTOR_LABELS = ['name' => 'Name', 'ic_no' => 'IC no.', 'phone' => 'Phone', 'email' => 'Email'];

    public Contractor $contractor;

    /**
     * The contractor's fields, and its directors as rows: key ("d" + id, or "n" + random for one added here), id, and
     * the DIRECTOR_LABELS fields.
     *
     * @var array<string, mixed>
     */
    public array $form = [];

    /** @var array<string, mixed>|null the record in the form's shape, read once a request */
    private ?array $record = null;

    public function mount(Contractor $contractor): void
    {
        abort_if($contractor->isClab(), 404);

        $this->contractor = $contractor;
        $this->form = $this->current();
    }

    /** @return array<string, mixed> every editable field as it is on the record, in the form's shape */
    private function current(): array
    {
        $c = $this->contractor;

        return $this->record ??= collect(self::LABELS)->keys()->mapWithKeys(fn (string $field) => [
            $field => $field === 'cidb_specializations' ? array_values($c->cidb_specializations ?? []) : (string) $c->{$field},
        ])->all() + [
            'directors' => $c->directors()->get()->map(fn (Director $d) => [
                'key' => 'd'.$d->id, 'id' => $d->id, 'name' => (string) $d->name, 'ic_no' => (string) $d->ic_no,
                'phone' => (string) $d->phone, 'email' => (string) $d->email,
            ])->all(),
        ];
    }

    /**
     * The contractor's fields as saved: trimmed, blanks as null, the SSM no. in capitals, the phone international,
     * specializations sorted.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function fields(array $values): array
    {
        return collect(self::LABELS)->keys()->mapWithKeys(fn (string $field) => [$field => match ($field) {
            'cidb_specializations' => collect(is_array($values[$field] ?? null) ? $values[$field] : [])
                ->filter(fn ($code) => is_string($code) && $code !== '')->unique()->sort()->values()->all(),
            'phone' => self::cleanedPhone($values[$field] ?? null),
            default => self::cleaned($values[$field] ?? null, $field === 'ssm_no'),
        }])->all();
    }

    /**
     * Directors as saved, by row key: trimmed, blanks as null, the IC no. in capitals, the phone international. A row
     * added and left blank doesn't count.
     *
     * @return array<string, array{name: mixed, ic_no: mixed, phone: mixed, email: mixed}>
     */
    private function directorRows(mixed $rows): array
    {
        $onRecord = $this->savedDirectorKeys();

        return collect(is_array($rows) ? $rows : [])
            ->filter(fn ($row) => is_array($row) && is_string($row['key'] ?? null))
            ->mapWithKeys(fn (array $row) => [$row['key'] => [
                'name' => self::cleaned($row['name'] ?? null),
                'ic_no' => self::cleaned($row['ic_no'] ?? null, code: true),
                'phone' => self::cleanedPhone($row['phone'] ?? null),
                'email' => self::cleaned($row['email'] ?? null),
            ]])
            ->reject(fn (array $row, string $key) => ! $onRecord->contains($key) && collect($row)->filter(fn ($v) => $v !== null)->isEmpty())
            ->sortKeys()
            ->all();
    }

    /** A phone number as it is saved: international where it can be told (PhoneNumber::international), blank as null. */
    private static function cleanedPhone(mixed $value): mixed
    {
        $value = self::cleaned($value);

        return is_string($value) ? PhoneNumber::international($value) : $value;
    }

    /** @return Collection<int, string> the row keys of the directors on record */
    private function savedDirectorKeys(): Collection
    {
        return collect($this->current()['directors'])->pluck('key');
    }

    /** @return list<string> the sections with a change on the form */
    protected function changedSections(): array
    {
        $saved = $this->fields($this->current());
        $form = $this->fields($this->form);

        return collect(self::SECTIONS)
            ->filter(fn (array $section, string $key) => $key === 'directors'
                ? $this->directorRows($this->current()['directors']) !== $this->directorRows($this->form['directors'] ?? [])
                : collect($section['fields'])->contains(fn (string $field) => $saved[$field] !== $form[$field]))
            ->keys()->all();
    }

    /**
     * What Save changes will change, by section, as shown in the list to confirm. The CIDB categories follow from the
     * specializations, so a change to them says so, in place of an Undo.
     *
     * @return array<string, array{title: string, changes: array<string, array{label: string, before: ?string, after: ?string, follows: ?string}>}>
     */
    #[Computed]
    public function changeList(): array
    {
        $saved = $this->fields($this->current());
        $form = $this->fields($this->form);

        return collect($this->changedSections())->mapWithKeys(function (string $section) use ($saved, $form) {
            $changes = $section === 'directors' ? $this->directorChanges() : collect(self::SECTIONS[$section]['fields'])
                ->reject(fn (string $field) => $saved[$field] === $form[$field])
                ->mapWithKeys(fn (string $field) => [$field => [
                    'label' => self::LABELS[$field], 'before' => $this->shown($field, $saved[$field]), 'after' => $this->shown($field, $form[$field]), 'follows' => null,
                ]])->all();

            if ($section === 'cidb') {
                $categories = fn (array $codes) => collect($codes)->map(fn (string $code) => Contractor::categoryOf($code))->unique()->sort()->values()->all();
                [$before, $after] = [$categories($saved['cidb_specializations']), $categories($form['cidb_specializations'])];
                if ($before !== $after) {
                    $names = fn (array $codes) => collect($codes)->map(fn (string $code) => config("cidb.categories.{$code}") ?? $code)->join(', ') ?: null;
                    $changes['cidb_categories'] = ['label' => 'CIDB category', 'before' => $names($before), 'after' => $names($after), 'follows' => 'Follows the specializations.'];
                }
            }

            return [$section => ['title' => self::SECTIONS[$section]['title'], 'changes' => $changes]];
        })->all();
    }

    /** @return array<string, array{label: string, before: ?string, after: ?string, follows: null}> directors added, removed or changed */
    private function directorChanges(): array
    {
        $saved = $this->directorRows($this->current()['directors']);
        $form = $this->directorRows($this->form['directors'] ?? []);
        $summary = fn (array $row) => collect($row)->filter(fn ($v) => $v !== null)->join(' · ') ?: null;
        $changes = [];

        // In the page's order: the directors on record, then those added here
        $keys = $this->savedDirectorKeys()->concat(collect($this->form['directors'] ?? [])->filter(fn ($row) => is_array($row))->pluck('key'))->unique();
        foreach ($keys as $key) {
            if (isset($saved[$key]) && ! isset($form[$key])) {
                $changes["directors.{$key}"] = ['label' => 'Removed', 'before' => $summary($saved[$key]), 'after' => null, 'follows' => null];
            } elseif (isset($saved[$key])) {
                foreach (self::DIRECTOR_LABELS as $field => $label) {
                    if ($saved[$key][$field] !== $form[$key][$field]) {
                        $changes["directors.{$key}.{$field}"] = ['label' => ($saved[$key]['name'] ?? 'Director').' · '.$label, 'before' => $saved[$key][$field], 'after' => $form[$key][$field], 'follows' => null];
                    }
                }
            } elseif (isset($form[$key])) {
                $changes["directors.{$key}"] = ['label' => 'Added', 'before' => null, 'after' => $summary($form[$key]), 'follows' => null];
            }
        }

        return $changes;
    }

    /** A value as people read it: specializations with their names. */
    private function shown(string $field, mixed $value): ?string
    {
        if ($field === 'cidb_specializations') {
            $names = $this->specializationOptions();

            return collect($value)->map(fn (string $code) => isset($names[$code]) && $names[$code] !== $code ? "{$code} – {$names[$code]}" : $code)->join(', ') ?: null;
        }

        return $value === null ? null : (string) $value;
    }

    /**
     * One change put back as it is on the record: a field, a director's field ("directors.d12.phone"), or a whole
     * director ("directors.d12" comes back if removed; "directors.n…", added here, goes).
     */
    protected function revert(string $key): void
    {
        $saved = $this->current();
        if (array_key_exists($key, self::LABELS)) {
            $this->form[$key] = $saved[$key];

            return;
        }
        if (preg_match('/^directors\.(\w+)(?:\.(\w+))?$/', $key, $match) !== 1) {
            return;
        }

        [$rowKey, $field] = [$match[1], $match[2] ?? null];
        $savedRows = collect($saved['directors'])->keyBy('key');
        $rows = collect($this->form['directors'] ?? [])->filter(fn ($row) => is_array($row) && is_string($row['key'] ?? null))->keyBy('key');

        if ($field !== null) {
            if ($savedRows->has($rowKey) && $rows->has($rowKey) && isset(self::DIRECTOR_LABELS[$field])) {
                $rows[$rowKey] = [...$rows[$rowKey], $field => $savedRows[$rowKey][$field]];
            }
        } elseif ($savedRows->has($rowKey)) {
            $rows[$rowKey] = $savedRows[$rowKey];
        } else {
            $rows->forget($rowKey);
        }

        // The directors on record in their order, then those added here
        $this->form['directors'] = $savedRows->keys()->filter(fn (string $k) => $rows->has($k))->map(fn (string $k) => $rows[$k])
            ->concat($rows->reject(fn ($row, string $k) => $savedRows->has($k)))->values()->all();
    }

    public function addDirector(): void
    {
        $this->form['directors'][] = ['key' => 'n'.Str::lower(Str::random(8)), 'id' => null, 'name' => '', 'ic_no' => '', 'phone' => '', 'email' => ''];
    }

    public function removeDirector(string $key): void
    {
        $this->form['directors'] = collect($this->form['directors'] ?? [])->reject(fn ($row) => is_array($row) && ($row['key'] ?? null) === $key)->values()->all();
        $this->resetValidation();
    }

    /** Validation rules for one section. */
    private function sectionRules(string $section): array
    {
        return match ($section) {
            'company' => [
                'form.name' => ['required', 'string', 'max:255'],
                'form.ssm_no' => ['required', 'string', 'max:30'],
                'form.email' => ['nullable', 'email', 'max:255'],
                'form.pic_name' => ['required', 'string', 'max:120'],
                'form.phone' => ['required', 'string', 'regex:'.PhoneNumber::INTERNATIONAL],
            ],
            'address' => [
                'form.address_line_1' => ['nullable', 'string', 'max:255'], 'form.address_line_2' => ['nullable', 'string', 'max:255'],
                'form.postcode' => ['nullable', 'digits:5'],
                'form.hq_city' => ['nullable', 'string', 'max:255'],
                'form.state' => ['required', Rule::in($this->states())],
            ],
            'cidb' => [
                'form.cidb_grade' => ['required', Rule::in($this->grades())],
                'form.cidb_specializations' => ['array'],
                'form.cidb_specializations.*' => ['string', Rule::in(array_keys($this->specializationOptions()))],
            ],
            'directors' => [
                'form.directors' => ['array'],
                'form.directors.*.name' => ['required', 'string', 'max:255'],
                'form.directors.*.ic_no' => ['required', 'string', 'max:20', 'distinct:ignore_case'],
                'form.directors.*.phone' => ['nullable', 'string', 'regex:'.PhoneNumber::INTERNATIONAL],
                'form.directors.*.email' => ['nullable', 'email', 'max:255'],
            ],
            default => [],
        };
    }

    /**
     * The sections changed, checked. A director row added and left blank is dropped first: it isn't a change.
     *
     * @param  list<string>  $sections
     */
    protected function validateSections(array $sections): void
    {
        if (in_array('directors', $sections, true)) {
            $kept = array_keys($this->directorRows($this->form['directors'] ?? []));
            $this->form['directors'] = collect($this->form['directors'] ?? [])
                ->filter(fn ($row) => is_array($row) && in_array($row['key'] ?? null, $kept, true))->values()->all();
        }

        // A number typed the local way, or kept so from before, is checked as flux:phone would give it
        if (in_array('company', $sections, true) && is_string($this->form['phone'] ?? null)) {
            $this->form['phone'] = PhoneNumber::international($this->form['phone']);
        }
        if (in_array('directors', $sections, true)) {
            foreach ($this->form['directors'] ?? [] as $i => $row) {
                if (is_string($row['phone'] ?? null)) {
                    $this->form['directors'][$i]['phone'] = PhoneNumber::international($row['phone']);
                }
            }
        }

        $attributes = collect(self::LABELS)->mapWithKeys(fn ($label, $f) => ["form.{$f}" => lcfirst($label)])
            ->merge(collect(self::DIRECTOR_LABELS)->mapWithKeys(fn ($label, $f) => ["form.directors.*.{$f}" => "director's ".lcfirst($label)]))
            ->put('form.directors.*.ic_no', "director's IC no.")
            ->put('form.ssm_no', 'SSM no.')->put('form.pic_name', 'person in charge')->put('form.phone', 'PIC phone')->put('form.cidb_grade', 'CIDB grade')
            ->all();

        $this->validate(collect($sections)->flatMap(fn (string $section) => $this->sectionRules($section))->all(), [
            'form.directors.*.ic_no.distinct' => 'Two directors have this IC no.',
            'form.phone.regex' => PhoneNumber::MESSAGE,
            'form.directors.*.phone.regex' => PhoneNumber::MESSAGE,
        ], $attributes);
    }

    /** Saves the changes confirmed: the contractor's fields, and directors added, changed or removed. */
    public function submit(): void
    {
        $sections = $this->changedSections();
        if (! $sections) {
            $this->backToRecord('Nothing changed.');

            return;
        }

        $this->validateConfirmed($sections);

        DB::transaction(function () use ($sections) {
            $fields = collect($sections)->flatMap(fn (string $section) => self::SECTIONS[$section]['fields'])->all();
            if ($fields) {
                $values = Arr::only($this->fields($this->form), $fields);
                if (array_key_exists('cidb_specializations', $values)) {
                    $values['cidb_specializations'] = $values['cidb_specializations'] ?: null;
                }
                $this->contractor->update($values);
            }
            if (in_array('directors', $sections, true)) {
                $this->saveDirectors();
            }
        });

        $titles = collect($sections)->map(fn (string $section) => self::SECTIONS[$section]['title']);
        $this->backToRecord($titles->count() === 1 ? "{$titles[0]} updated." : $titles->count().' sections updated: '.$titles->join(', ').'.');
    }

    private function saveDirectors(): void
    {
        $saved = $this->contractor->directors()->get()->keyBy(fn (Director $director) => 'd'.$director->id);
        $rows = $this->directorRows($this->form['directors'] ?? []);

        foreach ($saved as $key => $director) {
            isset($rows[$key]) ? $director->fill($rows[$key])->save() : $director->delete();
        }
        foreach (array_diff_key($rows, $saved->all()) as $row) {
            $this->contractor->directors()->create($row);
        }
    }

    protected function backToRecord(string $toast): void
    {
        $this->leaveFor(route('contractors.show', $this->contractor), $toast);
    }

    /** @return list<string> states to choose from, and the contractor's own */
    public function states(): array
    {
        return collect(Worker::STATES)->push($this->contractor->state)->filter()->unique()->values()->all();
    }

    /** @return list<string> CIDB grades to choose from, and the contractor's own */
    public function grades(): array
    {
        return collect(Contractor::CIDB_GRADES)->push($this->contractor->cidb_grade)->filter()->unique()->values()->all();
    }

    /** @return array<string, string> CIDB specializations, code => name, and any of the contractor's own not in the list */
    public function specializationOptions(): array
    {
        $names = config('cidb.specializations');
        foreach ($this->contractor->cidb_specializations ?? [] as $code) {
            $names[$code] ??= $code;
        }

        return $names;
    }

    public function render()
    {
        // The record's values, in the form's shape: the page compares the form with them to know if leaving loses changes.
        return view('livewire.contractors.edit-contractor', ['saved' => $this->current()])->title('Edit '.$this->contractor->name);
    }
}
