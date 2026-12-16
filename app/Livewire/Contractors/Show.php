<?php

namespace App\Livewire\Contractors;

use App\Livewire\Concerns\ListsWorkers;
use App\Livewire\Concerns\ViewOnlyInModule;
use App\Mail\MembershipRenewalReminder;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\ContractorDocument;
use App\Models\RecentView;
use App\Models\SpecialPassApplication;
use Flux\Flux;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/** Contractor details, for those who open Contractor (Super Admin > Users). */
#[Layout('layouts.app')]
class Show extends Component implements ViewOnlyInModule
{
    use ListsWorkers;
    use WithFileUploads;
    use WithPagination;

    private const TABS = ['overview', 'membership', 'status', 'special-pass', 'workers', 'documents'];

    public Contractor $contractor;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    /** Special pass application shown in the "View" flyout. */
    public ?int $viewingApplication = null;

    /** "Upload approval letter" modal fields. */
    public ?int $approvingApplication = null;

    public $approvalLetter;

    public string $approvalDate = '';

    /** "Upload document" modal fields. */
    public $documentFile;

    public string $documentName = '';

    public string $documentType = '';

    public function viewOnlyModule(): string
    {
        return 'contractor';
    }

    public function viewOnlyActions(): array
    {
        return ['viewApplication', 'downloadDocument', 'sortWorkers', 'exportWorkers', 'gotoPage', 'nextPage', 'previousPage', 'setPage'];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab', 'workerSearch'];
    }

    public function mount(Contractor $contractor): void
    {
        $this->contractor = $contractor;

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'overview';
        }

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }

        RecentView::record(auth()->user(), 'contractor', $contractor->id);

        // From a notification: open the special pass application.
        if (($id = (int) request()->query('application')) && $contractor->specialPassApplications()->whereKey($id)->exists()) {
            $this->tab = 'special-pass';
            $this->viewApplication($id);
        }
    }

    public function viewApplication(int $id): void
    {
        $this->viewingApplication = $this->contractor->specialPassApplications()->findOrFail($id)->id;
        Flux::modal('special-pass-application')->show();
    }

    /** Email the contractor a membership renewal reminder. Renewal itself is done outside SKIM. */
    public function sendRenewalEmail(): void
    {
        $c = $this->contractor;
        abort_if(! $c->email || ! $c->membership_expires_at, 403);

        Mail::to($c->email)->send(new MembershipRenewalReminder($c));

        $c->membershipReminders()->create([
            'sent_to' => $c->email,
            'sent_by' => auth()->user()->name,
            'sent_at' => now(),
        ]);
        $c->unsetRelation('membershipReminders');

        Flux::modal('renewal-email')->close();
        Flux::toast(text: "Renewal email sent to {$c->email}.", variant: 'success');
    }

    /** Open the "Upload approval letter" modal for an application Management have approved. */
    public function startApprovalLetter(int $id): void
    {
        $application = $this->contractor->specialPassApplications()->findOrFail($id);

        if ($application->status() !== 'awaiting_letter') {
            return;
        }

        $this->resetValidation();
        $this->reset('approvalLetter');
        $this->approvingApplication = $application->id;
        $this->approvalDate = today()->toDateString();
        Flux::modal('approval-letter')->show();
    }

    /**
     * Management approve the application in SKIM; the CEO then signs the letter. Uploading it issues the
     * passes: the application is approved as of the letter date and every worker on it gets a pass.
     */
    public function uploadApprovalLetter(): void
    {
        $application = $this->contractor->specialPassApplications()->findOrFail($this->approvingApplication);
        abort_unless($application->status() === 'awaiting_letter', 403);

        $this->validate([
            'approvalLetter' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'approvalDate' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$application->applied_at->toDateString()],
        ], [
            'approvalDate.after_or_equal' => 'The letter date cannot be before the application date ('.$application->applied_at->format('d M Y').').',
        ], [
            'approvalLetter' => 'approval letter',
            'approvalDate' => 'letter date',
        ]);

        $application->update([
            'approval_letter_path' => $this->approvalLetter->store("special-pass-letters/{$application->id}"),
            'approval_letter_name' => $this->approvalLetter->getClientOriginalName(),
            'approval_letter_uploaded_by' => auth()->user()->name,
            'approval_letter_uploaded_at' => now(),
        ]);
        $application->approve(Carbon::parse($this->approvalDate));

        $this->reset('approvalLetter', 'approvingApplication');
        Flux::modal('approval-letter')->close();
    }

    #[Computed]
    public function approvingApplicationModel(): ?SpecialPassApplication
    {
        return $this->approvingApplication ? $this->contractor->specialPassApplications()->find($this->approvingApplication) : null;
    }

    public function cancelApplication(int $id): void
    {
        $application = $this->contractor->specialPassApplications()->findOrFail($id);

        if ($application->isOpen()) {
            $application->update(['cancelled' => true]);
            $application->approvalRequest?->withdraw();
        }
    }

    public function specialPassApplication(): ?SpecialPassApplication
    {
        return $this->viewingApplication
            ? $this->contractor->specialPassApplications()->with('passes.application', 'approvalRequest.requester', 'approvalRequest.decider')->find($this->viewingApplication)
            : null;
    }

    public function uploadDocument(): void
    {
        $this->validate([
            'documentFile' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'documentName' => ['required', 'string', 'max:120'],
            'documentType' => ['required', Rule::in(array_keys(ContractorDocument::TYPES))],
        ], [], [
            'documentFile' => 'file',
            'documentName' => 'document name',
            'documentType' => 'type',
        ]);

        $this->contractor->documents()->create([
            'name' => trim($this->documentName),
            'type' => $this->documentType,
            'file_name' => $this->documentFile->getClientOriginalName(),
            'size' => $this->documentFile->getSize(),
            'path' => $this->documentFile->store("contractor-documents/{$this->contractor->id}"),
            'status' => 'pending',
            'uploaded_by' => auth()->user()->name,
            'uploaded_at' => now(),
        ]);

        $this->reset('documentFile', 'documentName', 'documentType');
        $this->contractor->unsetRelation('documents');
        Flux::modal('upload-document')->close();
    }

    public function downloadDocument(int $id)
    {
        $document = $this->contractor->documents()->findOrFail($id);

        // Prototype sample documents have no file behind them.
        abort_unless($document->path && Storage::exists($document->path), 404);
        ActivityLog::recordDownload('downloaded', "Document: {$document->file_name}", $this->contractor);

        return Storage::download($document->path, $document->file_name);
    }

    /**
     * Activity for the timeline, newest first.
     * Prototype: derived from the contractor's own dates rather than a real audit log.
     */
    public function activity(): array
    {
        $c = $this->contractor;
        $events = [];

        $events[] = ['date' => $c->registered_at, 'icon' => 'building', 'title' => 'Registered with CLAB', 'text' => "Assigned {$c->clab_id}."];

        if ($c->cidb_expires_at) {
            $events[] = ['date' => $c->cidb_expires_at->copy()->subYears(3), 'icon' => 'badge-check', 'title' => "CIDB grade {$c->cidb_grade} registered", 'text' => 'Valid for 3 years.'];
        }

        foreach ($c->membershipRenewals as $renewal) {
            $first = $renewal->starts_at->lte($c->registered_at);
            $events[] = [
                'date' => $renewal->paid_at,
                'icon' => 'id-card',
                'title' => $first ? 'Membership started' : 'Membership renewed',
                'text' => "{$renewal->termLabel()}, until {$renewal->ends_at->format('d M Y')}. RM ".number_format($renewal->amount, 2).' paid.',
            ];
        }

        foreach ($c->membershipReminders as $reminder) {
            $events[] = ['date' => $reminder->sent_at, 'icon' => 'mail', 'title' => 'Renewal email sent', 'text' => "To {$reminder->sent_to}, by {$reminder->sent_by}."];
        }

        // Status changes after the initial registration (that one is the "Registered" event above).
        foreach ($c->statusChanges->whereNotNull('from_status') as $change) {
            $events[] = [
                'date' => $change->changed_at,
                'icon' => 'refresh-cw',
                'title' => 'Status changed to '.$change->label($change->to_status),
                'text' => "{$change->reason} By {$change->changed_by}.",
                'alert' => $change->to_status === 'suspended',
            ];
        }

        foreach ($c->specialPassApplications()->withCount('passes')->get() as $application) {
            $workers = $application->passes_count.' '.str('worker')->plural($application->passes_count);
            $events[] = ['date' => $application->applied_at, 'icon' => 'id-card-lanyard', 'title' => 'Special pass applied', 'text' => "{$application->reference_no} for {$workers}."];

            if ($application->approved_at) {
                $events[] = ['date' => $application->approved_at, 'icon' => 'check', 'title' => 'Special pass approved', 'text' => "{$application->reference_no}, valid for ".SpecialPassApplication::VALID_DAYS.' days.'];
            }
        }

        foreach ($c->documents as $document) {
            $events[] = ['date' => $document->uploaded_at, 'icon' => 'file-text', 'title' => 'Document uploaded', 'text' => "{$document->name}, by {$document->uploaded_by}."];
        }

        foreach ([[$c->cidb_expires_at, 'CIDB registration expired'], [$c->membership_expires_at, 'Membership expired']] as [$date, $title]) {
            if ($date && $date->isPast()) {
                $events[] = ['date' => $date, 'icon' => 'circle-exclamation-point', 'title' => $title, 'text' => 'Renewal required.', 'alert' => true];
            }
        }

        return collect($events)->filter(fn ($e) => $e['date']->lte(today()))->sortByDesc('date')->values()->all();
    }

    public function render()
    {
        return view('livewire.contractors.show')->title($this->contractor->name);
    }
}
