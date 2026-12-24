<?php

namespace App\Models\Concerns;

use App\Support\ReceiptFees;

/** One fee (a ReceiptFees fee) on a receipt or a payment advice, as charged then: a rate changed since doesn't change it. */
trait IsFeeLine
{
    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'sst' => 'decimal:2'];
    }

    public function label(): string
    {
        return ReceiptFees::label($this->fee);
    }

    /** Whom it is paid to: "JIM". */
    public function payee(): string
    {
        return ReceiptFees::payeeLabel($this->fee);
    }

    /** As printed, with what it is for where the label doesn't say: "LEVY (NORMAL)", "OTHER FEES: Late collection". */
    public function printed(): string
    {
        return ReceiptFees::printedLabel($this->fee).($this->description ? ': '.$this->description : '');
    }

    public function total(): string
    {
        return ReceiptFees::rm(ReceiptFees::sen($this->amount) + ReceiptFees::sen($this->sst));
    }

    /** For the Activity Logs, beside its name: "900.00 + SST 72.00". */
    public function summary(): string
    {
        return "{$this->amount} + SST {$this->sst}".($this->description ? " ({$this->description})" : '');
    }
}
