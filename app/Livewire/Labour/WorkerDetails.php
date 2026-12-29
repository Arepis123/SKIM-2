<?php

namespace App\Livewire\Labour;

use App\Livewire\Concerns\ViewOnlyInModule;
use App\Models\ActivityLog;
use App\Models\Contractor;
use App\Models\RecentView;
use App\Models\Worker;
use App\Models\WorkerDocument;
use App\Support\OutsourceContract;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Renderless;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * Labour > All labours > Labour details: one foreign worker's record, laid out like Contractor details.
 * Tabs: Overview, Biodata (with next of kin), Skill, Employment (with past contractors) and Documents.
 * Staff edit the details (EditWorker) and upload documents (UploadWorkerDocuments) on pages of their own.
 */
#[Layout('layouts.app')]
class WorkerDetails extends Component implements ViewOnlyInModule
{
    use WithFileUploads;

    private const TABS = ['overview', 'biodata', 'skill', 'employment', 'documents'];

    public Worker $worker;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    /** New photo: saved as soon as it is chosen, as the next Photo document. */
    public $photo;

    /** Documents tab: the folder open ('' = all folders). In the history, so Back leaves the folder. */
    #[Url(as: 'doc', except: '', history: true)]
    public string $docType = '';

    /** Document waiting for "Delete" to be confirmed. */
    public ?int $deletingId = null;

    /** Full activity log: it shows the newest 20 events, and 20 more each time "View more" is pressed. */
    public const ACTIVITY_PAGE = 20;

    public int $activityShown = self::ACTIVITY_PAGE;

    public function viewOnlyModule(): string
    {
        return 'labour';
    }

    public function viewOnlyActions(): array
    {
        return ['downloadDocument', 'showMoreActivity'];
    }

    public function viewOnlyProperties(): array
    {
        return ['tab', 'docType'];
    }

    public function mount(Worker $worker): void
    {
        $this->worker = $worker->load('contractor');

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'overview';
        }

        RecentView::record(auth()->user(), 'worker', $worker->id);

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updatedPhoto(): void
    {
        $this->validate(['photo' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:2048']]);

        WorkerDocument::store($this->worker, $this->photo, 'photo', auth()->user());

        $this->reset('photo');
        $this->worker->unsetRelation('photo');
        Flux::modal('worker-photo')->close();
        Flux::toast(variant: 'success', text: 'Photo updated. Earlier photos stay in Documents.');
    }

    public function confirmDelete(int $id): void
    {
        $document = $this->worker->documents()->findOrFail($id);
        abort_unless($document->canBeDeletedBy(auth()->user()), 403);
        $this->deletingId = $document->id;
        Flux::modal('delete-document')->show();
    }

    public function deleteDocument(): void
    {
        $document = $this->worker->documents()->findOrFail($this->deletingId);
        abort_unless($document->canBeDeletedBy(auth()->user()), 403);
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

    /** The photo opened larger (clicked in the header): in the Activity Logs, as a document opened. */
    #[Renderless]
    public function viewPhoto(): void
    {
        if ($photo = $this->worker->photo) {
            ActivityLog::recordAction('viewed', "Photo: {$photo->file_name}", $this->worker);
        }
    }

    public function downloadDocument(int $id)
    {
        $document = $this->worker->documents()->findOrFail($id);

        // Prototype sample documents have no file behind them.
        abort_unless($document->path && Storage::exists($document->path), 404);
        ActivityLog::recordDownload('downloaded', "Document: {$document->file_name}", $this->worker);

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
        $vdr = $w->vdrBatchWorker?->hasContract() ? $w->vdrBatchWorker : null;
        foreach ($w->employments as $employment) {
            $transfer = $employment->localTransfer;
            $events[] = match (true) {
                ! $transfer => ['date' => $employment->started_at, 'icon' => 'building', 'title' => 'First employer', 'text' => "Placed with {$employment->contractor->name}".($vdr ? ' on a '.OutsourceContract::periodLabel($vdr->contract_months)." contract, by VDR batch {$vdr->batch->batch_no}" : '').'.'],
                $employment->contractor->isClab() => ['date' => $employment->started_at, 'icon' => 'undo-2', 'title' => 'Returned to CLAB', 'text' => "CLAB holds the worker until a new contractor takes them, by {$transfer->reference_no}."],
                default => ['date' => $employment->started_at, 'icon' => 'handshake', 'title' => 'Local transfer', 'text' => "To {$employment->contractor->name}".($transfer->isOutsource() && $transfer->hasContract() ? " on a {$transfer->contractPeriodLabel()} contract" : '').", by {$transfer->reference_no}."],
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
        $this->worker->load('employments.contractor', 'employments.localTransfer', 'contracts.contractor', 'contracts.localTransfer', 'contracts.batch', 'contracts.outsourceRenewal', 'vdrBatchWorker.batch.workorder', 'recruiter', 'statusChanges', 'leaveApplications', 'documents', 'photo');

        return view('livewire.labour.worker-details')->title($this->worker->name);
    }
}
