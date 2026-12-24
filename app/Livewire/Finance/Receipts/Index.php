<?php

namespace App\Livewire\Finance\Receipts;

use App\Livewire\Concerns\ArrangesColumns;
use App\Livewire\Concerns\ExportsList;
use App\Livewire\Concerns\ReceiptFigures;
use App\Livewire\Concerns\SavesViews;
use App\Models\Receipt;
use App\Support\Lists\ReceiptList;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Finance > All receipts: CLAB's official receipts, one row each, with what the ones shown come to. Each opens on its
 * own page (Show), to print, correct or cancel it. The gear menu exports the list in the queue, or lets each user pick
 * and arrange its columns (ReceiptList has the list's rules and columns).
 */
#[Layout('layouts.app')]
#[Title('All Receipts')]
class Index extends Component
{
    use ArrangesColumns, ExportsList, ReceiptFigures, SavesViews, WithPagination;

    private const FILTERS = ['search', 'type', 'status', 'region', 'from', 'to'];

    #[Url(except: '')]
    public string $search = '';

    /** A Receipt::TYPES key. */
    #[Url(except: '')]
    public string $type = '';

    /** A Receipt::STATUSES key. */
    #[Url(except: '')]
    public string $status = '';

    /** A Receipt::REGIONS key. */
    #[Url(except: '')]
    public string $region = '';

    /** The first and last day of the receipts' dates; null when the picker is cleared. */
    #[Url(except: null)]
    public ?string $from = null;

    #[Url(except: null)]
    public ?string $to = null;

    #[Url(except: 'received_on')]
    public string $sortBy = 'received_on';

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
        if (! array_key_exists($column, ReceiptList::SORTABLE)) {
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
        return count(array_intersect(['region', 'from', 'to'], array_keys($this->activeChips())));
    }

    /** @return array<string, string> */
    public function activeChips(): array
    {
        $day = fn (?string $date): ?string => ReceiptList::day($date)?->format('d M Y');

        return array_filter([
            'type' => isset(Receipt::TYPES[$this->type]) ? 'Type: '.Receipt::TYPES[$this->type]['label'] : null,
            'status' => isset(Receipt::STATUSES[$this->status]) ? 'Status: '.Receipt::STATUSES[$this->status] : null,
            'region' => isset(Receipt::REGIONS[$this->region]) ? 'Region: '.Receipt::REGIONS[$this->region] : null,
            'from' => ($from = $day($this->from)) ? "From {$from}" : null,
            'to' => ($to = $day($this->to)) ? "To {$to}" : null,
        ]);
    }

    #[Computed]
    public function receipts(): LengthAwarePaginator
    {
        return ReceiptList::query($this->listFilters(), auth()->user())->with(ReceiptList::relations($this->shownColumns))->paginate(15);
    }

    /** @return array{count: int, total: float} what the receipts the search and filters leave come to, without cancelled ones */
    #[Computed]
    public function shownTotal(): array
    {
        $row = ReceiptList::query($this->listFilters(), auth()->user())
            ->issued()->reorder()
            ->toBase()->selectRaw('count(*) as receipts, sum(receipts.total) as total')->first();

        return ['count' => (int) $row->receipts, 'total' => (float) $row->total];
    }

    protected function listDefinition(): string
    {
        return ReceiptList::class;
    }

    /** @return array{search: string, type: string, status: string, region: string, from: ?string, to: ?string, sortBy: string, sortDirection: string} */
    protected function listFilters(): array
    {
        return [
            'search' => $this->search, 'type' => $this->type, 'status' => $this->status, 'region' => $this->region,
            'from' => $this->from, 'to' => $this->to, 'sortBy' => $this->sortBy, 'sortDirection' => $this->sortDirection,
        ];
    }

    public function render(): View
    {
        return view('livewire.finance.receipts.index');
    }
}
