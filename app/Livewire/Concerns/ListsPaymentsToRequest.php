<?php

namespace App\Livewire\Concerns;

use App\Support\PaymentsToRequest;
use Livewire\Attributes\Locked;

/**
 * A dashboard with the card Payments to request (PaymentsToRequest; the user, 30 Dec 2026): Renewal's, for PLKS and
 * outsource, and VDR's. Each of its lists shows the first few until it is opened whole.
 */
trait ListsPaymentsToRequest
{
    /** @var list<string> the lists of payments to request opened whole, by kind: "plks.fomema" */
    #[Locked]
    public array $wholeLists = [];

    /** @return list<string> the kinds this dashboard has the card for, as PaymentsToRequest::of() takes them */
    abstract protected function paymentKinds(): array;

    /** Show a list of payments to request (PaymentsToRequest::LISTS) whole, or its first few again. */
    public function toggleList(string $kind, string $list): void
    {
        abort_unless(in_array($kind, $this->paymentKinds(), true) && isset(PaymentsToRequest::LISTS[$list]), 400);

        $key = "{$kind}.{$list}";
        $this->wholeLists = in_array($key, $this->wholeLists, true) ? array_values(array_diff($this->wholeLists, [$key])) : [...$this->wholeLists, $key];
    }

    /** @return array<string, array{label: string, total: int, rows: list<array<string, mixed>>}> the workorders or batches whose payment is still to be asked for, of $kind (PaymentsToRequest::of()) */
    public function paymentsToRequest(string $kind): array
    {
        return PaymentsToRequest::of($kind, array_values(array_filter(array_keys(PaymentsToRequest::LISTS), fn (string $list) => in_array("{$kind}.{$list}", $this->wholeLists, true))));
    }
}
