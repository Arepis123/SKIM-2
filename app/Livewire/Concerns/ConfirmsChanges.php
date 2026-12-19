<?php

namespace App\Livewire\Concerns;

use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * An edit page with many sections open at once (Edit worker, Edit contractor). Save changes (review) checks the
 * sections changed, then lists every change to confirm (the page's changeList, shown by x-confirm-changes), so a field
 * changed by accident shows before it's saved and Undo puts it back. x-unsaved-changes asks before leaving with
 * changes not saved; $done tells it the page is sending the user back on purpose.
 */
trait ConfirmsChanges
{
    /** Set as the page sends the user back (saved, or nothing to save): leaving then asks nothing. */
    #[Locked]
    public bool $done = false;

    /** @return list<string> the sections with a change on the form */
    abstract protected function changedSections(): array;

    /** @param  list<string>  $sections */
    abstract protected function validateSections(array $sections): void;

    /** Puts one change back as it is on the record: a changeList key. */
    abstract protected function revert(string $key): void;

    /** Back to the record's page, saying $toast. */
    abstract protected function backToRecord(string $toast): void;

    /** Save changes: the sections changed are checked, then every change is listed to confirm. */
    public function review(): void
    {
        $sections = $this->changedSections();
        if (! $sections) {
            $this->backToRecord('Nothing changed.');

            return;
        }

        $this->validateSections($sections);
        Flux::modal('confirm-changes')->show();
    }

    /** Undo in the list: puts that change back; with nothing left to save, the list closes. */
    public function undo(string $key): void
    {
        $this->revert($key);
        unset($this->changeList);

        if (! $this->changedSections()) {
            Flux::modal('confirm-changes')->close();
        }
    }

    /**
     * The sections checked again as Save changes is confirmed. If a check fails (an Undo can leave a pair half
     * filled), the list closes to show it on the form.
     *
     * @param  list<string>  $sections
     */
    protected function validateConfirmed(array $sections): void
    {
        try {
            $this->validateSections($sections);
        } catch (ValidationException $e) {
            Flux::modal('confirm-changes')->close();

            throw $e;
        }
    }

    /** Leaves for $url with a toast there, asking nothing. */
    protected function leaveFor(string $url, string $toast): void
    {
        session()->flash('toast', $toast);
        $this->done = true;
        $this->redirect($url, navigate: true);
    }

    /** A text value as it is saved: trimmed, blank as null, a code in capitals. */
    protected static function cleaned(mixed $value, bool $code = false): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);

        return match (true) {
            $value === '' => null,
            $code => strtoupper($value),
            default => $value,
        };
    }
}
