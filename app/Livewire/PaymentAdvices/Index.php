<?php

namespace App\Livewire\PaymentAdvices;

use App\Livewire\Concerns\ChangesPaymentAdvices;
use App\Models\PaymentAdvice;
use App\Support\AdvisedWork;
use App\Support\Lists\PaymentAdviceList;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Renewal > Payment Advices and VDR > Payment Advices (module): what contractors were asked to pay for PLKS renewals or
 * VDR, whoever issued it, and whether it is paid. Operation issue one here for a contractor with no application yet;
 * one for an application is issued from its page. Those issued in the module are printed, corrected and withdrawn here;
 * those issued in Finance only printed.
 */
#[Layout('layouts.app')]
#[Title('Payment Advices')]
class Index extends Component
{
    use ChangesPaymentAdvices, WithPagination;

    /** An AdvisedWork::PAYMENT_TYPES key, from the route. */
    #[Locked]
    public string $module;

    #[Url(except: '')]
    public string $search = '';

    /** A PaymentAdvice::STATUSES key. */
    #[Url(except: '')]
    public string $status = '';

    public function mount(string $module): void
    {
        $this->module = $module;

        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'status');
        $this->resetPage();
    }

    #[Computed]
    public function advices(): LengthAwarePaginator
    {
        return PaymentAdviceList::query([
            'search' => $this->search, 'type' => AdvisedWork::PAYMENT_TYPES[$this->module], 'status' => $this->status,
            'from' => null, 'to' => null, 'sortBy' => 'issued_on', 'sortDirection' => 'desc',
        ], auth()->user())->with('receipt', 'subject')->paginate(15);
    }

    /** The route of the form for a new one, or an advice to correct. */
    public function formUrl(?PaymentAdvice $advice = null): string
    {
        $pages = $this->module === 'vdr' ? 'vdr.advices' : 'renewals.advices';

        return $advice ? route("{$pages}.edit", $advice) : route("{$pages}.create");
    }

    public function render(): View
    {
        return view('livewire.payment-advices.index');
    }
}
