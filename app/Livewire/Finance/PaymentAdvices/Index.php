<?php

namespace App\Livewire\Finance\PaymentAdvices;

use App\Livewire\Concerns\ArrangesColumns;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\SavesViews;
use App\Models\PaymentAdvice;
use App\Models\Receipt;
use App\Support\Lists\PaymentAdviceList;
use App\Support\Lists\ReceiptList;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Finance > Payment Advices: what contractors were asked to pay, one row each, and which are still waiting for payment.
 * Each opens on its own page (Show), to print, correct or withdraw it, or to issue its receipt. The gear menu exports
 * the list in the queue, or lets each user pick and arrange its columns (PaymentAdviceList).
 */
#[Layout('layouts.app')]
#[Title('Payment Advices')]
class Index extends Component
{
    use ArrangesColumns, ExportsList, SavesViews, WithPagination;

    private const FILTERS = ['search', 'type', 'status', 'from', 'to'];

    #[Url(except: '')]
    public string $search = '';

    /** A Receipt::TYPES key. */
    #[Url(except: '')]
    public string $type = '';

    /** A PaymentAdvice::STATUSES key. */
    #[Url(except: '')]
    public string $status = '';

    /** The first and last day of the advices' dates; null when the picker is cleared. */
    #[Url(except: null)]
    public ?string $from = null;

    #[Url(except: null)]
    public ?string $to = null;

    #[Url(except: 'issued_on')]
    public string $sortBy = 'issued_on';

    #[Url(except: 'desc')]
    public string $sortDirection = 'desc';

    public function mount(): void
    {
        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, self::FILTERS, true)) {
            $this->resetPage();
        }
    }

    public function sort(string $column): void
    {
        if (! array_key_exists($column, PaymentAdviceList::SORTABLE)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function removeFilter(string $filter): void
    {
        if (in_array($filter, self::FILTERS, true)) {
            $this->reset($filter);
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(...self::FILTERS);
        $this->resetPage();
    }

    /** @return list<string> */
    protected function savedViewFields(): array
    {
        return self::FILTERS;
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->activeChips() !== [];
    }

    /** Filters set in the Filters popover (for its badge). */
    public function advancedFilterCount(): int
    {
        return count(array_intersect(['from', 'to'], array_keys($this->activeChips())));
    }

    /** @return array<string, string> */
    public function activeChips(): array
    {
        $day = fn (?string $date): ?string => ReceiptList::day($date)?->format('d M Y');

        return array_filter([
            'type' => isset(Receipt::TYPES[$this->type]) ? 'Type: '.Receipt::TYPES[$this->type]['label'] : null,
            'status' => isset(PaymentAdvice::STATUSES[$this->status]) ? 'Status: '.PaymentAdvice::STATUSES[$this->status]['label'] : null,
            'from' => ($from = $day($this->from)) ? "From {$from}" : null,
            'to' => ($to = $day($this->to)) ? "To {$to}" : null,
        ]);
    }

    #[Computed]
    public function advices(): LengthAwarePaginator
    {
        return PaymentAdviceList::query($this->listFilters(), auth()->user())->with(PaymentAdviceList::relations($this->shownColumns))->paginate(15);
    }

    /**
     * What waits for payment, how much of it for more than LATE_DAYS, and what was issued and paid this month.
     *
     * @return array{waiting: array{count: int, total: float}, late: array{count: int, total: float}, issued: array{count: int, total: float}, paid: array{count: int, total: float}}
     */
    #[Computed]
    public function stats(): array
    {
        $summed = function (Builder $query): array {
            $row = $query->toBase()->selectRaw('count(*) as records, sum(total) as total')->first();

            return ['count' => (int) $row->records, 'total' => (float) $row->total];
        };
        [$from, $to] = [today()->startOfMonth(), today()->endOfMonth()];

        return [
            'waiting' => $summed(PaymentAdvice::withStatus('waiting')),
            'late' => $summed(PaymentAdvice::withStatus('waiting')->issuedBetween(null, $this->lateBefore())),
            'issued' => $summed(PaymentAdvice::whereNull('withdrawn_at')->issuedBetween($from, $to)),
            'paid' => $summed(Receipt::issued()->whereNotNull('payment_advice_id')->receivedBetween($from, $to)),
        ];
    }

    /** The last day an advice still waiting for payment is late from. */
    public function lateBefore(): Carbon
    {
        return today()->subDays(PaymentAdvice::LATE_DAYS + 1);
    }

    protected function listDefinition(): string
    {
        return PaymentAdviceList::class;
    }

    /** @return array{search: string, type: string, status: string, from: ?string, to: ?string, sortBy: string, sortDirection: string} */
    protected function listFilters(): array
    {
        return [
            'search' => $this->search, 'type' => $this->type, 'status' => $this->status,
            'from' => $this->from, 'to' => $this->to, 'sortBy' => $this->sortBy, 'sortDirection' => $this->sortDirection,
        ];
    }

    public function render(): View
    {
        return view('livewire.finance.payment-advices.index');
    }
}
