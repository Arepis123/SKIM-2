<?php

namespace App\Livewire\Concerns;

use App\Models\PaymentRequestFile;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;

/**
 * A page where CIDB receipts are chosen for a green card payment request (PaymentRequestFile): several at once, each a row
 * until they are kept with the request. Its form is livewire.payment-requests.partials.receipt-files.
 */
trait TakesReceiptFiles
{
    use WithFileUploads;

    public const MAX_FILES = 10;

    /** Files just chosen (moved into $files). */
    public $incoming = [];

    public array $files = [];

    /** Files chosen: each becomes a row. One that can't be kept is turned away, so it doesn't hold up the next choice. */
    public function updatedIncoming(): void
    {
        try {
            $this->validate(['incoming.*' => self::receiptRules()], [], ['incoming.*' => 'file']);
        } catch (ValidationException $e) {
            $this->reset('incoming');

            throw $e;
        }

        foreach ((array) $this->incoming as $file) {
            if (count($this->files) >= self::MAX_FILES) {
                $this->addError('incoming', 'Up to '.self::MAX_FILES.' files at a time.');
                break;
            }
            $this->files[] = $file;
        }
        $this->reset('incoming');
    }

    public function dropFile(int $index): void
    {
        unset($this->files[$index]);
        $this->files = array_values($this->files);
    }

    public function resetFiles(): void
    {
        $this->reset('incoming', 'files');
        $this->resetValidation(['incoming', 'incoming.*', 'files', 'files.*']);
    }

    /** @return list<string> */
    protected static function receiptRules(): array
    {
        return ['file', 'mimes:'.implode(',', PaymentRequestFile::TYPES), 'max:'.PaymentRequestFile::MAX_KB];
    }
}
