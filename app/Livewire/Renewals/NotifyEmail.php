<?php

namespace App\Livewire\Renewals;

use App\Models\ActivityLog;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalLog;
use App\Models\PermitRenewalWorker;
use App\Models\RenewalDocument;
use App\Support\EpassFiles;
use App\Support\NotifyContractorEmail;
use Closure;
use Flux\Flux;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Renewal > PLKS renewal > Notify Contractor by Email (/renewals/{renewal}/notify-email), opened from Notify contractor
 * for the workers ticked there (?workers=1,2; every worker ready without it), or to send an earlier email again
 * (?again=5). The Email tab has the email telling a counter renewal's contractor that its passports are ready, written
 * from the template: on hold while the contractor has Runaway workers, else ready (NotifyContractorEmail::KINDS, as CLAB
 * writes it, the user, 23 Dec 2026). Staff change it as they like, upload each renewed worker's ePass and TP CIDB, which
 * SKIM tells apart by their names (EpassFiles) and keeps with the renewal's documents, and SKIM sends it (the user, 28 Dec
 * 2026): the workers are then recorded as told (PermitRenewal::emailContractor()). They can still copy it, or open it in
 * their own email app, for when SKIM can't send. The Template tab changes either email's template, with its variables:
 * everyone's, for every renewal, or their own version, which only they use. With a version of their own, their email is
 * written from it, or from everyone's if they choose.
 */
#[Layout('layouts.app')]
class NotifyEmail extends Component
{
    use WithFileUploads;

    public const TABS = ['email', 'template'];

    /** Everyone's template, or the user's own version. */
    public const TEMPLATES = ['mine' => 'My version', 'everyone' => 'Everyone\'s template'];

    /** Files at a time: PHP takes no more than 20 in one upload. */
    public const MAX_UPLOADS = 20;

    /** Each file, in bytes: Brevo, which sends SKIM's email (the user, 28 Dec 2026), takes files up to 4 MB. */
    public const MAX_FILE = 4 * 1024 * 1024;

    /** All the files of an email, in bytes: Brevo takes an email up to 20 MB, and files grow by a third once in one. */
    public const MAX_ATTACHED = 14 * 1024 * 1024;

    public PermitRenewal $renewal;

    #[Url(except: 'email')]
    public string $tab = 'email';

    public string $to = '';

    /** Who to copy the email to, from the template: several separated by commas. */
    public string $cc = '';

    public string $subject = '';

    public string $message = '';

    /** The email for this renewal: a NotifyContractorEmail::KINDS key. */
    #[Locked]
    public string $kind = 'ready';

    /** @var list<int> the renewal workers it is about */
    #[Locked]
    public array $workerIds = [];

    /** The PermitRenewalEmail being sent again: its workers are recorded as told already. */
    #[Locked]
    public ?int $againId = null;

    /** Files just chosen, kept with the renewal's documents at once. */
    public $incoming = [];

    /** @var list<int> documents to attach that aren't a worker's ePass or TP CIDB */
    #[Locked]
    public array $otherIds = [];

    /** @var list<int> workers' files not to attach: a wrong one taken off, say */
    #[Locked]
    public array $leftOutIds = [];

    /** @var array<int, string> each of the other documents => whose file it is, once staff say ("12:epass") */
    public array $fileIs = [];

    /** Whether each worker's ePass and TP CIDB go on their own record too, as asked of any document uploaded (the user, 23 Dec 2026). */
    public bool $onRecords = true;

    public string $templateCc = '';

    public string $templateSubject = '';

    public string $templateBody = '';

    /** The template the email is written from: a TEMPLATES key, 'mine' only for one with a version of their own. */
    public string $source = 'everyone';

    /** The email whose template the Template tab changes: a NotifyContractorEmail::KINDS key. */
    public string $editingKind = 'ready';

    /** Whose template of it the Template tab changes: a TEMPLATES key. */
    public string $editing = 'everyone';

    public function mount(PermitRenewal $renewal): void
    {
        $this->renewal = $renewal;
        abort_if($renewal->isFromEclab(), 404);
        $renewal->ensureNotDone();

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'email';
        }

        $sent = request()->filled('again') ? $renewal->emails()->findOrFail(request()->integer('again')) : null;
        $this->againId = $sent?->id;
        $this->workerIds = $sent->worker_ids ?? $this->readyWorkerIds(request()->query('workers'));
        abort_if($this->workerIds === [], 404);

        $this->kind = $this->editingKind = $sent->kind ?? NotifyContractorEmail::kindFor($renewal);
        $this->source = $this->editing = NotifyContractorEmail::own(auth()->user(), $this->kind) ? 'mine' : 'everyone';
        $this->loadTemplate();

        if ($sent) {
            [$this->to, $this->cc, $this->subject, $this->message] = [$sent->sent_to, (string) $sent->copied_to, $sent->subject, $sent->message];
            $this->otherIds = array_values(array_filter(array_column($sent->attachments, 'document_id')));
        } else {
            $this->startAgain();
        }
    }

    /**
     * The workers ready among those ticked in Notify contractor ($ticked: "12,15"), or every one when none are given.
     *
     * @return list<int>
     */
    private function readyWorkerIds(mixed $ticked): array
    {
        $ready = NotifyContractorEmail::readyWorkers($this->renewal)->pluck('id');

        return (is_string($ticked) && $ticked !== '' ? $ready->intersect(array_map('intval', explode(',', $ticked))) : $ready)->values()->all();
    }

    /** @return Collection<int, PermitRenewalWorker> the workers the email is about, by name */
    #[Computed]
    public function workers(): Collection
    {
        return $this->renewal->workers()->whereIn('id', $this->workerIds)->orderBy('name')->get();
    }

    /** @return Collection<int, PermitRenewalWorker> those of them JIM renewed: each has an ePass and a TP CIDB to send */
    #[Computed]
    public function renewed(): Collection
    {
        return $this->workers->filter(fn (PermitRenewalWorker $worker) => NotifyContractorEmail::hasEpass($worker))->values();
    }

    /** @return array<int, array<string, ?RenewalDocument>> renewal worker ID => EpassFiles::KINDS key => their file to attach */
    #[Computed]
    public function workerFiles(): array
    {
        return EpassFiles::byWorker($this->renewed, $this->renewal->documents()->whereNotIn('id', $this->leftOutIds)->get());
    }

    /** @return Collection<int, RenewalDocument> the other files to attach, in the order they were added */
    #[Computed]
    public function otherFiles(): Collection
    {
        return $this->renewal->documents()->whereIn('id', $this->otherIds)->reorder('id')->get()
            ->filter(fn (RenewalDocument $document) => EpassFiles::of($document->file_name, $this->renewed) === null)->values();
    }

    /**
     * Every file the email goes with, as PermitRenewalEmail keeps them: each worker's, the others, then CLAB's payment
     * form with the email on hold.
     *
     * @return list<array{name: string, size: int, document_id: ?int}>
     */
    #[Computed]
    public function attached(): array
    {
        $documents = collect($this->workerFiles)->flatMap(fn (array $files) => array_values(array_filter($files)))->concat($this->otherFiles);

        return [
            ...$documents->map(fn (RenewalDocument $document) => ['name' => $document->file_name, 'size' => (int) $document->size, 'document_id' => $document->id])->all(),
            ...($this->kind === 'hold' ? [[
                'name' => NotifyContractorEmail::PAYMENT_FORM_NAME, 'size' => filesize(resource_path(NotifyContractorEmail::PAYMENT_FORM)), 'document_id' => null,
            ]] : []),
        ];
    }

    /** @return list<string> "TP CIDB of Kyaw Zin": what isn't there to attach yet */
    #[Computed]
    public function missing(): array
    {
        return $this->renewed->flatMap(fn (PermitRenewalWorker $worker) => collect(EpassFiles::KINDS)
            ->reject(fn (array $kind, string $key) => $this->workerFiles[$worker->id][$key])
            ->map(fn (array $kind) => "{$kind['label']} of {$worker->name}")->values())->all();
    }

    /**
     * Files chosen: kept with the renewal's documents at once, so none is lost if the email waits. A worker's, by its
     * name, is named as CLAB does; when only one worker is renewed, "ePass.pdf" is enough to tell.
     */
    public function updatedIncoming(): void
    {
        $this->renewal->ensureNotDone();
        try {
            $this->validate([
                'incoming' => ['array', 'max:'.self::MAX_UPLOADS],
                'incoming.*' => ['file', 'mimes:'.implode(',', EpassFiles::EMAIL_TYPES), 'max:'.self::MAX_FILE / 1024],
            ], ['incoming.max' => 'Up to '.self::MAX_UPLOADS.' files at a time.'], ['incoming.*' => 'file']);
        } catch (ValidationException $e) {
            $this->reset('incoming');

            throw $e;
        }

        DB::transaction(function () {
            $names = [];
            foreach ($this->incoming as $file) {
                $document = RenewalDocument::store($this->renewal, $file, auth()->user());
                if ($is = $this->workerFileIn($file)) {
                    $this->nameAs($document, $is['worker'], $is['kind']);
                } else {
                    $this->otherIds[] = $document->id;
                }
                $names[] = $document->file_name;
            }
            if ($names !== []) {
                PermitRenewalLog::event($this->renewal, count($names).' '.str('document')->plural(count($names)).' uploaded: '.implode(', ', $names).'.', auth()->user()->name);
            }
        });

        $this->reset('incoming');
        $this->forgetFiles();
    }

    /** @return array{worker: PermitRenewalWorker, kind: string}|null whose file $file is, if its name says */
    private function workerFileIn(UploadedFile $file): ?array
    {
        $name = $file->getClientOriginalName();
        $only = $this->renewed->count() === 1 ? $this->renewed->first() : null;

        return EpassFiles::of($name, $this->renewed) ?? ($only ? EpassFiles::of("{$only->passport_no} {$name}", $this->renewed) : null);
    }

    /** $document is $worker's $kind file: named so, and said on it. */
    private function nameAs(RenewalDocument $document, PermitRenewalWorker $worker, string $kind): void
    {
        $document->update([
            'file_name' => EpassFiles::nameFor($worker, $kind, pathinfo($document->file_name, PATHINFO_EXTENSION)),
            'description' => EpassFiles::KINDS[$kind]['label'],
        ]);
    }

    /** Staff say whose file another one is ("12:epass"): it takes the place of the one that was there. */
    public function updatedFileIs(string $value, string $documentId): void
    {
        $this->renewal->ensureNotDone();
        $document = $this->otherFiles->firstWhere('id', (int) $documentId);
        [$workerId, $kind] = explode(':', $value) + [1 => ''];
        $worker = $this->renewed->firstWhere('id', (int) $workerId);
        abort_unless($document && $worker && isset(EpassFiles::KINDS[$kind]) && RenewalDocument::suitsWorkerRecord($document->file_name), 400);

        if ($there = $this->workerFiles[$worker->id][$kind]) {
            $this->leftOutIds[] = $there->id;
        }
        $this->nameAs($document, $worker, $kind);
        unset($this->fileIs[$document->id]);
        $this->forgetFiles();
    }

    /** Not with this email. It stays in the renewal's documents, where whoever uploaded it can delete it. */
    public function leaveOut(int $documentId): void
    {
        $this->otherIds = array_values(array_diff($this->otherIds, [$documentId]));
        $this->leftOutIds[] = $documentId;
        $this->forgetFiles();
    }

    private function forgetFiles(): void
    {
        unset($this->workerFiles, $this->otherFiles, $this->attached, $this->missing);
    }

    /** Whether SKIM can send it: on the live server, only once its email is set up. Elsewhere it goes to the log, to try it. */
    private function canSend(): bool
    {
        return NotifyContractorEmail::mailProblem() === null || ! app()->isProduction();
    }

    /** Checked, then asked once more: who it goes to, with what, and what SKIM records. */
    public function confirmSend(): void
    {
        $this->checkEmail();
        Flux::modal('send-email')->show();
    }

    private function checkEmail(): void
    {
        abort_unless($this->canSend(), 403);
        $this->validate([
            'to' => ['required', 'string', 'max:500', $this->emailAddresses()],
            'cc' => ['nullable', 'string', 'max:500', $this->emailAddresses()],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:20000'],
        ], ['to.required' => 'Key in the contractor\'s email address.'], ['to' => 'To', 'cc' => 'CC']);

        // From the Documents tab, which takes larger ones
        if ($tooBig = array_column(array_filter($this->attached, fn (array $file) => $file['size'] > self::MAX_FILE), 'name')) {
            throw ValidationException::withMessages(['attached' => implode(', ', $tooBig).': over '.Number::fileSize(self::MAX_FILE).', too big for an email. Leave '
                .(count($tooBig) === 1 ? 'it' : 'them').' out, or upload a smaller copy.']);
        }

        $size = array_sum(array_column($this->attached, 'size'));
        if ($size > self::MAX_ATTACHED) {
            throw ValidationException::withMessages(['attached' => 'The files are '.Number::fileSize($size, 1).' in all. An email takes up to '.Number::fileSize(self::MAX_ATTACHED)
                .': leave some out, or notify the contractor about fewer workers at a time.']);
        }
    }

    /** Off it goes, with what SKIM records of it. When the mail server refuses it, nothing is recorded: staff try again. */
    public function send(): void
    {
        $this->renewal->ensureNotDone();
        $this->checkEmail();
        $by = auth()->user();
        $again = $this->againId !== null;

        // Someone else told the contractor, or sent it, since this page was opened
        if (! $again && NotifyContractorEmail::readyWorkers($this->renewal)->whereIn('id', $this->workerIds)->count() !== count($this->workerIds)) {
            Flux::modal('send-email')->close();
            $this->addError('send', 'Not sent: the contractor has already been notified about some of these workers. Go back to the renewal to see where it stands.');

            return;
        }

        try {
            DB::transaction(function () use ($by, $again) {
                if ($this->onRecords) {
                    $this->putOnRecords();
                }
                $this->renewal->emailContractor($by, [
                    'kind' => $this->kind,
                    'to' => NotifyContractorEmail::addresses($this->to),
                    'cc' => NotifyContractorEmail::addresses($this->cc),
                    'subject' => trim($this->subject),
                    'message' => NotifyContractorEmail::lines($this->message),
                ], $this->workerIds, $this->attached, $again);
            });
        } catch (TransportExceptionInterface $e) {
            report($e);
            $this->renewal->refresh();
            $this->forgetFiles();
            Flux::modal('send-email')->close();
            $this->addError('send', 'Not sent: the mail server refused the email, or can\'t be reached. Nothing was recorded. Check the addresses and try again.');

            return;
        }

        $sentTo = implode(', ', NotifyContractorEmail::addresses($this->to));
        session()->flash('toast', NotifyContractorEmail::mailProblem()
            ? 'Recorded, but not really sent: email isn\'t set up here, so SKIM wrote it to its log.'
            : "Email sent to {$sentTo}.".($again ? '' : ' Next: hand the passports over when they come, or send them by reverse courier.'));
        $this->redirectRoute('renewals.show', $this->renewal, navigate: true);
    }

    /** Each worker's ePass and TP CIDB on their record too, unless it is there already (from the Documents tab, say). */
    private function putOnRecords(): void
    {
        foreach ($this->renewed->load('labourWorker') as $worker) {
            foreach (array_filter($this->workerFiles[$worker->id]) as $kind => $document) {
                if ($worker->labourWorker && ! $document->workerDocuments()->where('worker_id', $worker->labourWorker->id)->exists()) {
                    $document->putOnRecordOf($worker->labourWorker, EpassFiles::KINDS[$kind]['type'], auth()->user());
                }
            }
        }
    }

    public function updatedSource(): void
    {
        if (! isset(self::TEMPLATES[$this->source]) || ! NotifyContractorEmail::own(auth()->user(), $this->kind)) {
            $this->source = 'everyone';
        }
        $this->startAgain();
    }

    public function updatedEditingKind(): void
    {
        if (! isset(NotifyContractorEmail::KINDS[$this->editingKind])) {
            $this->editingKind = $this->kind;
        }
        $this->loadTemplate();
    }

    public function updatedEditing(): void
    {
        if (! isset(self::TEMPLATES[$this->editing])) {
            $this->editing = 'everyone';
        }
        $this->loadTemplate();
    }

    /** The email written again from the template, the changes made to it gone. */
    public function startAgain(): void
    {
        $this->resetValidation();
        $email = NotifyContractorEmail::for($this->renewal, $this->workers, auth()->user(), $this->kind, own: $this->source === 'mine');
        $this->to = (string) $this->renewal->contractor->email;
        $this->cc = $email['cc'];
        $this->subject = $email['subject'];
        $this->message = $email['message'];
    }

    /** The template being changed, as saved: for one without a version of their own yet, everyone's to start from. */
    private function loadTemplate(): void
    {
        $this->resetValidation();
        $template = ($this->editing === 'mine' ? NotifyContractorEmail::own(auth()->user(), $this->editingKind) : null) ?? NotifyContractorEmail::shared($this->editingKind);
        $this->templateCc = $template['cc'];
        $this->templateSubject = $template['subject'];
        $this->templateBody = $template['body'];
    }

    /** SKIM's own subject and message back in the form, saved only with Save. SKIM's has no CC: the form's stays. */
    public function restoreTemplate(): void
    {
        $this->resetValidation();
        $this->templateSubject = NotifyContractorEmail::DEFAULTS[$this->editingKind]['subject'];
        $this->templateBody = NotifyContractorEmail::DEFAULTS[$this->editingKind]['body'];
    }

    public function saveTemplate(): void
    {
        $this->validate([
            'templateCc' => ['nullable', 'string', 'max:500', $this->emailAddresses()],
            'templateSubject' => ['required', 'string', 'max:200', $this->knownVariables(inSubject: true)],
            'templateBody' => ['required', 'string', 'max:10000', $this->knownVariables(inSubject: false)],
        ], [], ['templateCc' => 'CC', 'templateSubject' => 'subject', 'templateBody' => 'message']);

        $this->templateCc = implode(', ', NotifyContractorEmail::addresses($this->templateCc));
        $name = NotifyContractorEmail::KINDS[$this->editingKind];
        $thisEmail = $this->editingKind === $this->kind;

        if ($this->editing === 'mine') {
            NotifyContractorEmail::saveOwn(auth()->user(), $this->editingKind, $this->templateCc, $this->templateSubject, $this->templateBody);
            if ($thisEmail) {
                $this->source = 'mine';
                $this->startAgain();
            }
            Flux::toast(variant: 'success', text: "Your version of {$name} saved. Only you use it.".($thisEmail ? ' The email is written again from it.' : ''));

            return;
        }

        NotifyContractorEmail::saveShared(auth()->user(), $this->editingKind, $this->templateCc, $this->templateSubject, $this->templateBody);
        $rewritten = $thisEmail && $this->source === 'everyone';
        if ($rewritten) {
            $this->startAgain();
        }
        Flux::toast(variant: 'success', text: "Everyone's template of {$name} saved, for every PLKS renewal.".($rewritten ? ' The email is written again from it.' : ''));
    }

    /** Back to everyone's template of the email being changed, for every one after (this one too, if it is that email). */
    public function deleteOwnTemplate(): void
    {
        abort_unless(NotifyContractorEmail::own(auth()->user(), $this->editingKind), 400);
        NotifyContractorEmail::deleteOwn(auth()->user(), $this->editingKind);
        $this->loadTemplate();
        if ($this->editingKind === $this->kind) {
            $this->source = 'everyone';
            $this->startAgain();
        }
        Flux::toast(variant: 'success', text: 'Your version of '.NotifyContractorEmail::KINDS[$this->editingKind].' deleted. Everyone\'s template is used again.');
    }

    public function downloadPaymentForm(): BinaryFileResponse
    {
        ActivityLog::recordAction('downloaded', 'Payment form: '.NotifyContractorEmail::PAYMENT_FORM_NAME, $this->renewal);

        return response()->download(resource_path(NotifyContractorEmail::PAYMENT_FORM), NotifyContractorEmail::PAYMENT_FORM_NAME);
    }

    /** A rule refusing anything but email addresses, one or several. */
    private function emailAddresses(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $wrong = array_filter(NotifyContractorEmail::addresses((string) $value),
                fn (string $address) => validator(['address' => $address], ['address' => 'email'])->fails());
            if ($wrong !== []) {
                $fail(implode(', ', $wrong).': not '.(count($wrong) === 1 ? 'an email address' : 'email addresses').'. Separate several addresses with a comma.');
            }
        };
    }

    /** A rule refusing a variable SKIM doesn't know, or a list in the subject. */
    private function knownVariables(bool $inSubject): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($inSubject) {
            $wrong = NotifyContractorEmail::wrongVariables((string) $value, $inSubject);
            $lists = array_values(array_intersect($wrong, NotifyContractorEmail::LISTS));
            $unknown = array_values(array_diff($wrong, $lists));
            $problems = array_filter([
                $unknown ? implode(', ', $unknown).': not '.(count($unknown) === 1 ? 'a variable' : 'variables').' SKIM knows. Pick from Variables.' : null,
                $lists ? implode(', ', $lists).': a list goes in the message only.' : null,
            ]);
            if ($problems !== []) {
                $fail(implode(' ', $problems));
            }
        };
    }

    public function render()
    {
        $this->renewal->loadMissing('contractor');

        return view('livewire.renewals.notify-email', [
            'shared' => NotifyContractorEmail::shared($this->editingKind),
            'own' => NotifyContractorEmail::own(auth()->user(), $this->editingKind),
            'ownForEmail' => NotifyContractorEmail::own(auth()->user(), $this->kind),
            'mailProblem' => NotifyContractorEmail::mailProblem(),
            'canSend' => $this->canSend(),
            'runaways' => $this->kind === 'hold' ? $this->renewal->contractorRunaways()->count() : 0,
        ])->title('Notify Contractor by Email · '.$this->renewal->workorder_no);
    }
}
