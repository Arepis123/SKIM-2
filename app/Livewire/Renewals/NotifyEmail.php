<?php

namespace App\Livewire\Renewals;

use App\Models\ActivityLog;
use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Support\NotifyContractorEmail;
use Closure;
use Flux\Flux;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Renewal > PLKS renewal > Notify Contractor by Email (/renewals/{renewal}/notify-email), opened in a new tab from
 * Notify contractor. The Email tab has the email telling a counter renewal's contractor that its passports are ready,
 * written from the template for the workers whose passport is: on hold while the contractor has Runaway workers, else
 * ready (NotifyContractorEmail::KINDS, as CLAB writes it, the user, 23 Dec 2026), with what to attach. Staff change it
 * as they like, then copy it, or open it in their email app to attach the files and send it: SKIM keeps neither the
 * email nor those changes. The Template tab changes either email's template, with its variables: everyone's, for every
 * renewal, or their own version, which only they use. With a version of their own, their email is written from it, or
 * from everyone's if they choose.
 */
#[Layout('layouts.app')]
class NotifyEmail extends Component
{
    public const TABS = ['email', 'template'];

    /** Everyone's template, or the user's own version. */
    public const TEMPLATES = ['mine' => 'My version', 'everyone' => 'Everyone\'s template'];

    /** CLAB's form for paying into its account, with the account no., attached to the email on hold. */
    public const PAYMENT_FORM = 'files/borang-bayaran-atas-talian.pdf';

    public PermitRenewal $renewal;

    #[Url(except: 'email')]
    public string $tab = 'email';

    public string $to = '';

    public string $subject = '';

    public string $message = '';

    /** The email for this renewal: a NotifyContractorEmail::KINDS key. */
    #[Locked]
    public string $kind = 'ready';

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
        $ready = $renewal->workers()->where('stage', 'tp_received')->get()->contains(fn (PermitRenewalWorker $worker) => ! $worker->isOnHold());
        abort_if($renewal->isFromEclab() || ! $ready, 404);

        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'email';
        }

        $this->kind = $this->editingKind = NotifyContractorEmail::kindFor($renewal);
        $this->source = $this->editing = NotifyContractorEmail::own(auth()->user(), $this->kind) ? 'mine' : 'everyone';
        $this->loadTemplate();
        $this->startAgain();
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
        $email = NotifyContractorEmail::for($this->renewal, auth()->user(), $this->kind, own: $this->source === 'mine');
        $this->to = (string) $this->renewal->contractor->email;
        $this->subject = $email['subject'];
        $this->message = $email['message'];
    }

    /** The template being changed, as saved: for one without a version of their own yet, everyone's to start from. */
    private function loadTemplate(): void
    {
        $this->resetValidation();
        $template = ($this->editing === 'mine' ? NotifyContractorEmail::own(auth()->user(), $this->editingKind) : null) ?? NotifyContractorEmail::shared($this->editingKind);
        $this->templateSubject = $template['subject'];
        $this->templateBody = $template['body'];
    }

    /** SKIM's own template back in the form, saved only with Save. */
    public function restoreTemplate(): void
    {
        $this->resetValidation();
        $this->templateSubject = NotifyContractorEmail::DEFAULTS[$this->editingKind]['subject'];
        $this->templateBody = NotifyContractorEmail::DEFAULTS[$this->editingKind]['body'];
    }

    public function saveTemplate(): void
    {
        $this->validate([
            'templateSubject' => ['required', 'string', 'max:200', $this->knownVariables(inSubject: true)],
            'templateBody' => ['required', 'string', 'max:10000', $this->knownVariables(inSubject: false)],
        ], [], ['templateSubject' => 'subject', 'templateBody' => 'message']);

        $name = NotifyContractorEmail::KINDS[$this->editingKind];
        $thisEmail = $this->editingKind === $this->kind;

        if ($this->editing === 'mine') {
            NotifyContractorEmail::saveOwn(auth()->user(), $this->editingKind, $this->templateSubject, $this->templateBody);
            if ($thisEmail) {
                $this->source = 'mine';
                $this->startAgain();
            }
            Flux::toast(variant: 'success', text: "Your version of {$name} saved. Only you use it.".($thisEmail ? ' The email is written again from it.' : ''));

            return;
        }

        NotifyContractorEmail::saveShared(auth()->user(), $this->editingKind, $this->templateSubject, $this->templateBody);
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
        ActivityLog::recordAction('downloaded', 'Payment form: Borang Bayaran Atas Talian.pdf', $this->renewal);

        return response()->download(resource_path(self::PAYMENT_FORM), 'Borang Bayaran Atas Talian.pdf');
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

        $ready = NotifyContractorEmail::readyWorkers($this->renewal);

        return view('livewire.renewals.notify-email', [
            'shared' => NotifyContractorEmail::shared($this->editingKind),
            'own' => NotifyContractorEmail::own(auth()->user(), $this->editingKind),
            'ownForEmail' => NotifyContractorEmail::own(auth()->user(), $this->kind),
            // An ePass and TP CIDB only for a worker renewed
            'renewed' => $ready->reject(fn (PermitRenewalWorker $worker) => in_array($worker->outcome, ['not_renewed', 'not_submitted'], true)),
            'runaways' => $this->kind === 'hold' ? $this->renewal->contractorRunaways()->count() : 0,
        ])->title('Notify Contractor by Email · '.$this->renewal->workorder_no);
    }
}
