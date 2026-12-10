<?php

namespace App\Livewire\Labour;

use App\Livewire\Concerns\ViewOnlyForManagement;
use App\Models\Contractor;
use App\Models\RecentView;
use App\Models\Recruiter;
use App\Models\Worker;
use App\Models\WorkerDocument;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Labour > All labours > Labour details: one foreign worker's record, laid out like Contractor details.
 * Tabs: Overview, Biodata (with next of kin), Skill, Employment (with past contractors) and Documents.
 * Each card on Biodata, Skill and Employment is edited in its own modal (the legacy form's "Update").
 * Management may open it from search, view only (confirmed by CLAB, 7 Dec 2026).
 */
#[Layout('layouts.app')]
class WorkerDetails extends Component implements ViewOnlyForManagement
{
    use WithFileUploads;

    private const TABS = ['overview', 'biodata', 'skill', 'employment', 'documents'];

    public Worker $worker;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    /**
     * Editable sections: modal title => the worker fields it edits. The employer itself changes only
     * by local transfer, and the movement status only through Change status.
     */
    public const SECTIONS = [
        'personal' => ['title' => 'Personal details', 'fields' => ['name', 'gender', 'date_of_birth', 'place_of_birth', 'nationality', 'phone', 'address_line1', 'address_line2', 'address_line3', 'postcode', 'state', 'home_address']],
        'passport' => ['title' => 'Passport and permit', 'fields' => ['passport_no', 'old_passport_no', 'passport_issue_place', 'passport_expires_at', 'permit_no', 'permit_expires_at', 'entered_at']],
        'kin' => ['title' => 'Next of kin', 'fields' => ['next_of_kin_name', 'next_of_kin_relationship', 'next_of_kin_phone']],
        'bank' => ['title' => 'Bank and contributions', 'fields' => ['bank_name', 'bank_account_no', 'bank_draft_no', 'socso_no', 'kwsp_no']],
        'skill' => ['title' => 'Trade and skill', 'fields' => ['work_trade', 'scc_accredited_at', 'scc_ref_no']],
        'green_card' => ['title' => 'CIDB Green Card', 'fields' => ['green_card_no', 'green_card_expires_at', 'biometric_registered']],
        'employment' => ['title' => 'Current employment', 'fields' => ['type', 'contract_expires_at', 'salary', 'recruiter_id', 'person_in_charge', 'jtk_submitted', 'jtk_reference_no']],
    ];

    /** Field labels, shared by the edit modal and its validation messages. */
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

    /** Section being edited, and its values (worker field => value). */
    public ?string $section = null;

    public array $form = [];

    /** New photo: saved as soon as it is chosen, as the next Photo document. */
    public $photo;

    /** Documents tab: show one type only ('' = all). */
    #[Url(as: 'doc', except: '')]
    public string $docType = '';

    /** "Upload documents" modal: files just chosen (moved into $files), then one row per file. */
    public $incoming = [];

    public array $files = [];

    /** @var list<array{type: string, file_no: string, description: string}> */
    public array $uploads = [];

    /** Document waiting for "Delete" to be confirmed. */
    public ?int $deletingId = null;

    public const MAX_UPLOADS = 10;

    /** Full activity log: it shows the newest 20 events, and 20 more each time "View more" is pressed. */
    public const ACTIVITY_PAGE = 20;

    public int $activityShown = self::ACTIVITY_PAGE;

    public function mount(Worker $worker): void
    {
        $this->worker = $worker->load('contractor');

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'overview';
        }

        RecentView::record(auth()->user(), 'worker', $worker->id);
    }

    public function viewOnlyActions(): array
    {
        return ['downloadDocument', 'showMoreActivity'];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab', 'docType'];
    }

    public function edit(string $section): void
    {
        abort_unless(isset(self::SECTIONS[$section]), 404);

        $this->section = $section;
        $this->form = collect(self::SECTIONS[$section]['fields'])->mapWithKeys(function ($field) {
            $value = $this->worker->{$field};

            return [$field => match (true) {
                $value instanceof CarbonInterface => $value->toDateString(),
                is_bool($value) => $value,
                default => (string) $value,
            }];
        })->all();

        $this->resetValidation();
        Flux::modal('edit-details')->show();
    }

    /** Validation rules for the section being edited. */
    private function sectionRules(): array
    {
        $id = $this->worker->id;
        $text = ['nullable', 'string', 'max:120'];
        $date = ['nullable', 'date'];

        return match ($this->section) {
            'personal' => [
                'form.name' => ['required', 'string', 'max:120'],
                'form.gender' => ['required', Rule::in(array_keys(Worker::GENDERS))],
                'form.date_of_birth' => ['required', 'date', 'before_or_equal:'.today()->subYears(18)->toDateString()],
                'form.place_of_birth' => $text,
                'form.nationality' => ['required', Rule::in(Worker::NATIONALITIES)],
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
                'form.bank_name' => ['nullable', 'string', 'max:60'], 'form.bank_account_no' => ['nullable', 'string', 'max:30'],
                'form.bank_draft_no' => ['nullable', 'string', 'max:30'], 'form.socso_no' => ['nullable', 'string', 'max:30'],
                'form.kwsp_no' => ['nullable', 'string', 'max:30'],
            ],
            'skill' => [
                'form.work_trade' => ['nullable', Rule::in(array_keys(Worker::WORK_TRADES))],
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
                'form.recruiter_id' => ['nullable', Rule::exists('recruiters', 'id')], 'form.person_in_charge' => $text,
                'form.jtk_submitted' => ['boolean'],
                'form.jtk_reference_no' => ['nullable', 'string', 'max:40', 'required_if:form.jtk_submitted,true'],
            ],
            default => [],
        };
    }

    public function save(): void
    {
        abort_unless(isset(self::SECTIONS[$this->section]), 400);

        $attributes = collect(self::LABELS)->mapWithKeys(fn ($label, $f) => ["form.{$f}" => lcfirst($label)])->all();
        $this->validate($this->sectionRules(), [
            'form.date_of_birth.before_or_equal' => 'The worker must be at least 18 years old.',
            'form.permit_no.regex' => 'The permit no. must start with EP, then 18 letters or digits (e.g. EP900516228180525F09).',
            'form.jtk_reference_no.required_if' => 'Enter the JTK reference no. once submitted.',
        ], $attributes);

        $values = collect($this->form)->map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v)->all();
        foreach (['passport_no', 'old_passport_no', 'permit_no', 'green_card_no', 'scc_ref_no', 'jtk_reference_no'] as $code) {
            if (isset($values[$code])) {
                $values[$code] = strtoupper($values[$code]);
            }
        }

        // A new passport: the previous number becomes the old passport no. (the legacy "Update Passport").
        $w = $this->worker;
        if ($this->section === 'passport' && $values['passport_no'] !== $w->passport_no && ($values['old_passport_no'] ?? null) === $w->old_passport_no) {
            $values['old_passport_no'] = $w->passport_no;
        }
        if ($this->section === 'employment' && ! $values['jtk_submitted']) {
            $values['jtk_reference_no'] = null;
        }

        $w->update($values);

        $title = self::SECTIONS[$this->section]['title'];
        $this->reset('section', 'form');
        Flux::modal('edit-details')->close();
        Flux::toast(variant: 'success', text: "{$title} updated.");
    }

    public function updatedPhoto(): void
    {
        $this->validate(['photo' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:2048']]);

        $this->storeDocument($this->photo, 'photo');

        $this->reset('photo');
        $this->worker->unsetRelation('photo');
        Flux::modal('worker-photo')->close();
        Flux::toast(variant: 'success', text: 'Photo updated. Earlier photos stay in Documents.');
    }

    /** Files chosen in the upload modal: one row each, with a guessed type and the worker's current number. */
    public function updatedIncoming(): void
    {
        try {
            $this->validate(['incoming.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:10240']], [], ['incoming.*' => 'file']);
        } catch (ValidationException $e) {
            $this->reset('incoming');

            throw $e;
        }

        foreach ((array) $this->incoming as $file) {
            if (count($this->files) >= self::MAX_UPLOADS) {
                $this->addError('incoming', 'Up to '.self::MAX_UPLOADS.' files at a time.');
                break;
            }

            [$type, $description] = WorkerDocument::guess($file->getClientOriginalName());
            $this->files[] = $file;
            $this->uploads[] = ['type' => $type, 'file_no' => $this->defaultFileNo($type), 'description' => $description];
        }

        $this->reset('incoming');
    }

    /** Changing a row's type refills its document no. from the worker's record. */
    public function updatedUploads($value, string $key): void
    {
        [$index, $field] = explode('.', $key);
        if ($field === 'type') {
            $this->uploads[$index]['file_no'] = $this->defaultFileNo($value);
        }
    }

    private function defaultFileNo(string $type): string
    {
        $field = WorkerDocument::FILE_NO_FIELDS[$type] ?? null;

        return $field ? (string) $this->worker->{$field} : '';
    }

    public function removeUpload(int $index): void
    {
        unset($this->files[$index], $this->uploads[$index]);
        $this->files = array_values($this->files);
        $this->uploads = array_values($this->uploads);
    }

    public function resetUploads(): void
    {
        $this->reset('incoming', 'files', 'uploads');
        $this->resetValidation();
    }

    public function uploadDocuments(): void
    {
        // A PLKS or passport no. may become the worker's own, so each is checked like the field it updates.
        $this->withValidator(fn ($validator) => $validator->after(function ($validator) {
            foreach ($this->uploads as $i => $row) {
                if ($problem = $this->fileNoProblem($row['type'] ?? '', strtoupper(trim((string) ($row['file_no'] ?? ''))))) {
                    $validator->errors()->add("uploads.{$i}.file_no", $problem);
                }
            }
        }))->validate([
            'files' => ['required', 'array', 'max:'.self::MAX_UPLOADS],
            'uploads.*.type' => ['required', Rule::in(array_keys(WorkerDocument::TYPES))],
            'uploads.*.file_no' => ['nullable', 'string', 'max:40'],
            'uploads.*.description' => ['nullable', 'string', 'max:200', 'required_if:uploads.*.type,other'],
        ], [
            'files.required' => 'Choose at least one file.',
            'uploads.*.description.required_if' => 'Specify what this document is.',
        ], ['uploads.*.type' => 'type', 'uploads.*.file_no' => 'document no.', 'uploads.*.description' => 'description']);

        $changes = $this->numberChanges();
        $count = count($this->files);

        DB::transaction(function () use ($changes) {
            // Numbers first, so a new passport's files are already named after it.
            if ($changes) {
                $this->worker->update($changes);
            }
            foreach ($this->files as $i => $file) {
                $row = $this->uploads[$i];
                $this->storeDocument($file, $row['type'], $row['file_no'], $row['description']);
            }
        });

        $this->resetUploads();
        $this->worker->unsetRelation('documents');
        $this->worker->unsetRelation('photo');
        Flux::modal('upload-documents')->close();
        Flux::toast(variant: 'success', text: collect([
            $count.' '.str('document')->plural($count).' uploaded.',
            isset($changes['permit_no']) ? "Permit no. updated to {$changes['permit_no']}." : null,
            isset($changes['passport_no']) ? "Passport no. updated to {$changes['passport_no']}; {$changes['old_passport_no']} is now the old passport no." : null,
        ])->filter()->implode(' '));
    }

    /** Why a row's document no. can't be used, or null. Only a PLKS, a passport and a police report need one. */
    private function fileNoProblem(string $type, string $no): ?string
    {
        $takenByAnother = fn (string $field) => Worker::where($field, $no)->whereKeyNot($this->worker->id)->exists();

        return match ($type) {
            'permit' => match (true) {
                $no === '' => 'Enter the permit no. on this PLKS.',
                ! preg_match(Worker::PERMIT_NO_PATTERN, $no) => 'The permit no. must start with EP, then 18 letters or digits.',
                $takenByAnother('permit_no') => 'Another worker has this permit no.',
                default => null,
            },
            'passport' => match (true) {
                $no === '' => 'Enter the passport no.',
                strlen($no) > 20 => 'The passport no. must not be longer than 20 characters.',
                $takenByAnother('passport_no') => 'Another worker has this passport no.',
                default => null,
            },
            'police_report' => $no === '' ? 'Enter the report no.' : null,
            default => null,
        };
    }

    /**
     * The worker's numbers after this upload: the last PLKS and passport in it become current, and the
     * previous passport no. becomes the old one. A number already on an earlier document of this worker
     * (a rescan of an old PLKS or passport) changes nothing.
     */
    private function numberChanges(): array
    {
        $changes = [];
        foreach (WorkerDocument::FILE_NO_FIELDS as $type => $field) {
            $no = collect($this->uploads)->where('type', $type)->map(fn ($row) => strtoupper(trim((string) $row['file_no'])))->filter()->last();
            $onFile = $this->worker->documents()->where('type', $type)->pluck('file_no')
                ->push($type === 'passport' ? $this->worker->old_passport_no : null);

            if ($no && $no !== $this->worker->{$field} && ! $onFile->contains($no)) {
                $changes[$field] = $no;
            }
        }

        if (isset($changes['passport_no'])) {
            $changes['old_passport_no'] = $this->worker->passport_no;
        }

        return $changes;
    }

    /** Store a file as the next version of its type, named like E2087904-PLKS-2.pdf. */
    private function storeDocument($file, string $type, ?string $fileNo = null, ?string $description = null): WorkerDocument
    {
        $sequence = WorkerDocument::nextSequence($this->worker, $type);
        $name = WorkerDocument::storedName($this->worker, $type, $sequence, $file->getClientOriginalExtension() ?: $file->extension());

        return $this->worker->documents()->create([
            'type' => $type,
            'sequence' => $sequence,
            'file_name' => $name,
            'original_name' => $file->getClientOriginalName(),
            'file_no' => strtoupper(trim((string) $fileNo)) ?: null,
            'description' => trim((string) $description) ?: null,
            'size' => $file->getSize(),
            'path' => $file->storeAs("worker-documents/{$this->worker->id}", $name),
            'uploaded_by' => auth()->user()->name,
            'uploaded_at' => now(),
        ]);
    }

    public function confirmDelete(int $id): void
    {
        $this->deletingId = $this->worker->documents()->findOrFail($id)->id;
        Flux::modal('delete-document')->show();
    }

    public function deleteDocument(): void
    {
        $document = $this->worker->documents()->findOrFail($this->deletingId);
        // A police report's file is shared by every worker named in it: it goes with the last link to it.
        if ($document->path && ! $document->fileIsShared()) {
            Storage::delete($document->path);
        }
        $document->delete();

        $this->reset('deletingId');
        $this->worker->unsetRelation('documents');
        $this->worker->unsetRelation('photo');
        Flux::modal('delete-document')->close();
        Flux::toast(text: "{$document->file_name} deleted.");
    }

    public function downloadDocument(int $id)
    {
        $document = $this->worker->documents()->findOrFail($id);

        // Prototype sample documents have no file behind them.
        abort_unless($document->path && Storage::exists($document->path), 404);

        return Storage::download($document->path, $document->file_name);
    }

    /** Documents for the tab: in type order, newest version first, with the current one of each renewing type marked. */
    public function documentList()
    {
        $order = array_flip(array_keys(WorkerDocument::TYPES));
        $documents = $this->worker->documents->sortBy([fn ($a, $b) => ($order[$a->type] ?? 99) <=> ($order[$b->type] ?? 99), ['sequence', 'desc']])->values();
        $current = $documents->groupBy('type')->map(fn ($group) => $group->first()->id);

        return $documents->each(fn ($d) => $d->setAttribute('is_current', (WorkerDocument::TYPES[$d->type]['renews'] ?? false) && $current[$d->type] === $d->id));
    }

    /**
     * Activity for the timeline, newest first. A 'timed' event shows its time as well as its date.
     * Prototype: derived from the worker's own records rather than a real audit log.
     *
     * @return list<array{date: CarbonInterface, icon: string, title: string, text: string, timed?: bool, alert?: bool}>
     */
    public function activity(): array
    {
        $w = $this->worker;
        $events = [];

        if ($w->entered_at) {
            $events[] = ['date' => $w->entered_at, 'icon' => 'plane-landing', 'title' => 'Entered Malaysia', 'text' => 'Date of entry on the work permit.'];
        }

        // A worker brought in by an outsource VDR batch starts with its contractor on CLAB's contract
        $vdrContract = $w->vdrBatchWorker?->batch?->contract_no ? $w->vdrBatchWorker->batch : null;
        foreach ($w->employments as $employment) {
            $transfer = $employment->localTransfer;
            $events[] = match (true) {
                ! $transfer => ['date' => $employment->started_at, 'icon' => 'building', 'title' => 'First employer', 'text' => "Placed with {$employment->contractor->name}".($vdrContract ? " on contract {$vdrContract->contract_no} ({$vdrContract->contractPeriodLabel()}), by VDR batch {$vdrContract->batch_no}" : '').'.'],
                $employment->contractor->isClab() => ['date' => $employment->started_at, 'icon' => 'undo-2', 'title' => 'Returned to CLAB', 'text' => "CLAB holds the worker until a new contractor takes them, by {$transfer->reference_no}."],
                default => ['date' => $employment->started_at, 'icon' => 'arrow-left-right', 'title' => 'Local transfer', 'text' => "To {$employment->contractor->name}".($transfer->isOutsource() && $transfer->contract_no ? " on contract {$transfer->contract_no} ({$transfer->contractPeriodLabel()})" : '').", by {$transfer->reference_no}."],
            };
        }

        // Every status and substatus change, as the audit trail: from what, to what, why and by whom
        $state = fn (string $status, ?string $substatus) => collect([Worker::STATUSES[$status]['label'] ?? ucfirst($status), $substatus])->filter()->implode(' · ');
        foreach ($w->statusChanges as $change) {
            $events[] = [
                'date' => $change->changed_at,
                'timed' => true,
                'icon' => 'refresh-cw',
                'title' => 'Status changed to '.$state($change->to_status, $change->to_substatus),
                'text' => collect([
                    $change->from_status ? 'From '.$state($change->from_status, $change->from_substatus).'.' : null,
                    filled($change->reason) ? Str::finish(trim($change->reason), '.') : null,
                    "By {$change->changed_by}.",
                ])->filter()->implode(' '),
                'alert' => $change->to_status === 'inactive',
            ];
        }

        foreach ($w->leaveApplications as $leave) {
            $events[] = ['date' => $leave->applied_at, 'timed' => true, 'icon' => 'calendar', 'title' => 'Leave applied', 'text' => "{$leave->reference_no}, {$leave->leave_from->format('d M Y')} to {$leave->return_by->format('d M Y')}."];

            if ($leave->returned_at) {
                $events[] = ['date' => $leave->returned_at, 'icon' => 'undo-2', 'title' => 'Back from leave', 'text' => "{$leave->reference_no}."];
            } elseif ($leave->status() === 'overdue') {
                $events[] = ['date' => $leave->return_by, 'icon' => 'circle-exclamation-point', 'title' => 'Not back from leave', 'text' => "{$leave->reference_no}: due back {$leave->return_by->format('d M Y')}.", 'alert' => true];
            }
        }

        foreach ($w->documents as $document) {
            $events[] = ['date' => $document->uploaded_at, 'timed' => true, 'icon' => 'file-text', 'title' => $document->typeLabel().' uploaded', 'text' => "{$document->file_name}, by {$document->uploaded_by}."];
        }

        foreach ([[$w->permit_expires_at, 'Work permit expired'], [$w->passport_expires_at, 'Passport expired']] as [$date, $title]) {
            if ($date && $date->isPast()) {
                $events[] = ['date' => $date, 'icon' => 'circle-exclamation-point', 'title' => $title, 'text' => 'Renewal required.', 'alert' => true];
            }
        }

        // Up to now, so a change made today shows straight away
        return collect($events)->filter(fn ($e) => $e['date']->lte(now()))->sortByDesc('date')->values()->all();
    }

    public function showMoreActivity(): void
    {
        $this->activityShown += self::ACTIVITY_PAGE;
    }

    /** Leave applications, newest first, for the Overview table. */
    public function leaveApplications()
    {
        return $this->worker->leaveApplications()->get();
    }

    /** Recruiters to choose from when editing the employment terms, by name. */
    public function recruiterOptions(): Collection
    {
        return Recruiter::orderBy('name')->get();
    }

    /** "Valid", "Expiring" or "Expired", with its tone, for a stat in the strip. */
    public static function validity($date): array
    {
        $tone = Contractor::expiryTone($date);

        return [match ($tone) {
            'expired' => 'Expired',
            'soon' => 'Expiring',
            default => $date ? 'Valid' : '—',
        }, $tone];
    }

    public function render()
    {
        $this->worker->load('employments.contractor', 'employments.localTransfer', 'contracts.contractor', 'contracts.localTransfer', 'contracts.batch', 'vdrBatchWorker.batch.workorder', 'recruiter', 'statusChanges', 'leaveApplications', 'documents', 'photo');

        return view('livewire.labour.worker-details')->title($this->worker->name);
    }
}
