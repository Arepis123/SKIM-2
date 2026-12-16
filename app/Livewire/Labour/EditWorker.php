<?php

namespace App\Livewire\Labour;

use App\Models\Recruiter;
use App\Models\Worker;
use App\Support\OptionLists;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Labour > All labours > Labour details > Edit (/labour/workers/{worker}/edit): the worker's details, one card per
 * section (the legacy form's "Update"). A card's Edit button on the details page opens it at that card (?section=).
 * Only the sections changed are checked and saved, so a legacy record with gaps in one section can still be
 * corrected in another. The employer changes only by local transfer, and the movement status only through Change status.
 */
#[Layout('layouts.app')]
class EditWorker extends Component
{
    /** Editable sections, in page order: title, the details tab it is shown on, and the worker fields it edits. */
    public const SECTIONS = [
        'personal' => ['title' => 'Personal details', 'tab' => 'biodata', 'fields' => ['name', 'gender', 'date_of_birth', 'place_of_birth', 'nationality', 'phone', 'address_line1', 'address_line2', 'address_line3', 'postcode', 'state', 'home_address']],
        'passport' => ['title' => 'Passport and permit', 'tab' => 'biodata', 'fields' => ['passport_no', 'old_passport_no', 'passport_issue_place', 'passport_expires_at', 'permit_no', 'permit_expires_at', 'entered_at']],
        'kin' => ['title' => 'Next of kin', 'tab' => 'biodata', 'fields' => ['next_of_kin_name', 'next_of_kin_relationship', 'next_of_kin_phone']],
        'bank' => ['title' => 'Bank and contributions', 'tab' => 'biodata', 'fields' => ['bank_name', 'bank_account_no', 'bank_draft_no', 'socso_no', 'kwsp_no']],
        'skill' => ['title' => 'Trade and skill', 'tab' => 'skill', 'fields' => ['work_trade', 'scc_accredited_at', 'scc_ref_no']],
        'green_card' => ['title' => 'CIDB Green Card', 'tab' => 'skill', 'fields' => ['green_card_no', 'green_card_expires_at', 'biometric_registered']],
        'employment' => ['title' => 'Current employment', 'tab' => 'employment', 'fields' => ['type', 'contract_expires_at', 'salary', 'recruiter_id', 'person_in_charge', 'jtk_submitted', 'jtk_reference_no']],
    ];

    /** Field labels, shared by the form and its validation messages. */
    public const LABELS = [
        'name' => 'Name', 'gender' => 'Gender', 'date_of_birth' => 'Date of birth', 'place_of_birth' => 'Place of birth',
        'nationality' => 'Nationality', 'phone' => 'Phone', 'address_line1' => 'Address line 1', 'address_line2' => 'Address line 2',
        'address_line3' => 'Address line 3', 'postcode' => 'Postcode', 'state' => 'State', 'home_address' => 'Home address',
        'passport_no' => 'Passport no.', 'old_passport_no' => 'Old passport no.', 'passport_issue_place' => 'Place of issue',
        'passport_expires_at' => 'Passport expiry', 'permit_no' => 'Permit no. (PLKS)', 'permit_expires_at' => 'Permit expiry',
        'entered_at' => 'Date of entry',
        'next_of_kin_name' => 'Name', 'next_of_kin_relationship' => 'Relationship', 'next_of_kin_phone' => 'Phone',
        'bank_name' => 'Bank', 'bank_account_no' => 'Account no.', 'bank_draft_no' => 'Bank draft no.', 'socso_no' => 'SOCSO no.', 'kwsp_no' => 'KWSP no.',
        'work_trade' => 'Work trade', 'scc_accredited_at' => 'Date accredited', 'scc_ref_no' => 'Certificate ref. no.',
        'green_card_no' => 'Card no.', 'green_card_expires_at' => 'Expiry', 'biometric_registered' => 'Biometric registered',
        'type' => 'Worker type', 'contract_expires_at' => 'Contract expiry', 'salary' => 'Salary (RM)', 'recruiter_id' => 'Recruiter',
        'person_in_charge' => 'Person in charge (CLAB)', 'jtk_submitted' => 'Submitted to JTK', 'jtk_reference_no' => 'JTK reference no.',
    ];

    /** Fields saved in capitals. */
    private const CODES = ['passport_no', 'old_passport_no', 'permit_no', 'green_card_no', 'scc_ref_no', 'jtk_reference_no'];

    public Worker $worker;

    /** The section the page was opened at (a SECTIONS key), or '' for the top. */
    #[Locked]
    public string $focus = '';

    /** @var array<string, string|bool> worker field => value */
    public array $form = [];

    public function mount(Worker $worker): void
    {
        $this->worker = $worker->load('contractor');
        $section = (string) request()->query('section');
        $this->focus = isset(self::SECTIONS[$section]) ? $section : '';
        $this->form = $this->current();
    }

    /** @return array<string, string|bool> every editable field as it is on the worker's record */
    private function current(): array
    {
        return collect(self::SECTIONS)->pluck('fields')->flatten()->mapWithKeys(function (string $field) {
            $value = $this->worker->{$field};

            return [$field => match (true) {
                $value instanceof CarbonInterface => $value->toDateString(),
                is_bool($value) => $value,
                default => (string) $value,
            }];
        })->all();
    }

    /** @return list<string> the sections with a field changed on the form */
    private function changedSections(): array
    {
        $current = $this->current();
        $same = fn ($a, $b) => is_bool($b) ? (bool) $a === $b : trim((string) $a) === trim((string) $b);

        return collect(self::SECTIONS)
            ->filter(fn (array $section) => collect($section['fields'])->contains(fn (string $field) => ! $same($this->form[$field] ?? null, $current[$field])))
            ->keys()->all();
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
                'form.phone' => ['nullable', 'string', 'max:20'],
                'form.address_line1' => $text, 'form.address_line2' => $text, 'form.address_line3' => $text,
                'form.postcode' => ['nullable', 'digits:5'],
                'form.state' => ['nullable', Rule::in(Worker::STATES)],
                'form.home_address' => ['nullable', 'string', 'max:255'],
            ],
            'passport' => [
                'form.passport_no' => ['required', 'string', 'max:20', Rule::unique('workers', 'passport_no')->ignore($id)],
                'form.old_passport_no' => ['nullable', 'string', 'max:20'],
                'form.passport_issue_place' => $text,
                'form.passport_expires_at' => ['required', 'date'],
                'form.permit_no' => ['nullable', 'string', 'regex:'.Worker::PERMIT_NO_PATTERN, Rule::unique('workers', 'permit_no')->ignore($id)],
                'form.permit_expires_at' => $date,
                'form.entered_at' => ['nullable', 'date', 'before_or_equal:today'],
            ],
            'kin' => [
                'form.next_of_kin_name' => $text, 'form.next_of_kin_relationship' => ['nullable', 'string', 'max:40'],
                'form.next_of_kin_phone' => ['nullable', 'string', 'max:20'],
            ],
            'bank' => [
                'form.bank_name' => ['nullable', Rule::in(OptionLists::values('banks', $this->worker->bank_name))], 'form.bank_account_no' => ['nullable', 'string', 'max:30'],
                'form.bank_draft_no' => ['nullable', 'string', 'max:30'], 'form.socso_no' => ['nullable', 'string', 'max:30'],
                'form.kwsp_no' => ['nullable', 'string', 'max:30'],
            ],
            'skill' => [
                'form.work_trade' => ['nullable', Rule::in(array_keys(OptionLists::codes('work-trades', $this->worker->work_trade)))],
                'form.scc_accredited_at' => ['nullable', 'date', 'before_or_equal:today', 'required_with:form.scc_ref_no'],
                'form.scc_ref_no' => ['nullable', 'string', 'max:40', 'required_with:form.scc_accredited_at'],
            ],
            'green_card' => [
                'form.green_card_no' => ['nullable', 'string', 'max:30', 'required_with:form.green_card_expires_at'],
                'form.green_card_expires_at' => ['nullable', 'date', 'required_with:form.green_card_no'],
                'form.biometric_registered' => ['boolean'],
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

    public function submit()
    {
        $sections = $this->changedSections();
        if (! $sections) {
            return $this->backToWorker('Nothing changed.');
        }

        $attributes = collect(self::LABELS)->mapWithKeys(fn ($label, $f) => ["form.{$f}" => lcfirst($label)])->all();
        $this->validate(collect($sections)->flatMap(fn (string $section) => $this->sectionRules($section))->all(), [
            'form.date_of_birth.before_or_equal' => 'The worker must be at least 18 years old.',
            'form.permit_no.regex' => 'The permit no. must start with EP, then 18 letters or digits (e.g. EP900516228180525F09).',
            'form.jtk_reference_no.required_if' => 'Enter the JTK reference no. once submitted.',
        ], $attributes);

        $fields = collect($sections)->flatMap(fn (string $section) => self::SECTIONS[$section]['fields'])->all();
        $values = collect($this->form)->only($fields)->map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v)->all();
        foreach (self::CODES as $code) {
            if (isset($values[$code])) {
                $values[$code] = strtoupper($values[$code]);
            }
        }

        // A new passport: the previous number becomes the old passport no. (the legacy "Update Passport").
        $w = $this->worker;
        if (in_array('passport', $sections, true) && $values['passport_no'] !== $w->passport_no && ($values['old_passport_no'] ?? null) === $w->old_passport_no) {
            $values['old_passport_no'] = $w->passport_no;
        }
        if (in_array('employment', $sections, true) && ! $values['jtk_submitted']) {
            $values['jtk_reference_no'] = null;
        }

        $w->update($values);

        $titles = collect($sections)->map(fn (string $section) => self::SECTIONS[$section]['title']);

        return $this->backToWorker(
            $titles->count() === 1 ? "{$titles[0]} updated." : $titles->count().' sections updated: '.$titles->join(', ').'.',
            $this->focus ?: $sections[0],
        );
    }

    /** Back to the details page, on the tab showing $section (or where the page was opened from). */
    private function backToWorker(string $toast, ?string $section = null)
    {
        session()->flash('toast', $toast);

        return $this->redirect($this->backUrl($section ?? $this->focus), navigate: true);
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
        return view('livewire.labour.edit-worker')->title('Edit '.$this->worker->name);
    }
}
