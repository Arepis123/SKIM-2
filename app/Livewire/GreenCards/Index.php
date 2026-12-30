<?php

namespace App\Livewire\GreenCards;

use App\Models\GreenCardReplacement;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Renewal > Green Card: the green cards replaced outside a renewal (GreenCardReplacement), one row a worker, newest first.
 * A row opens the replacement (Show). New ones are opened on a page of their own (Create).
 */
#[Layout('layouts.app')]
#[Title('Green Card Replacements')]
class Index extends Component
{
    use WithPagination;

    #[Url(except: '')]
    public string $search = '';

    /** A GreenCardReplacement::REASONS key. */
    #[Url(except: '')]
    public string $reason = '';

    /** A GreenCardReplacement::STAGES key. */
    #[Url(except: '')]
    public string $status = '';

    public function mount(): void
    {
        if (session()->has('toast')) {
            Flux::toast(variant: 'success', text: session('toast'));
        }
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'reason', 'status'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset('search', 'reason', 'status');
        $this->resetPage();
    }

    public function hasFilters(): bool
    {
        return trim($this->search) !== '' || $this->reason !== '' || $this->status !== '';
    }

    #[Computed]
    public function replacements(): LengthAwarePaginator
    {
        $term = '%'.trim($this->search).'%';

        return GreenCardReplacement::query()->with('contractor', 'paymentRequests')
            ->when(isset(GreenCardReplacement::REASONS[$this->reason]), fn (Builder $query) => $query->where('reason', $this->reason))
            ->when(isset(GreenCardReplacement::STAGES[$this->status]), fn (Builder $query) => $query->where('stage', $this->status))
            ->when(trim($this->search) !== '', fn (Builder $query) => $query->where(fn (Builder $q) => $q
                ->where('workorder_no', 'like', $term)->orWhere('name', 'like', $term)->orWhere('passport_no', 'like', $term)
                ->orWhere('proforma_invoice', 'like', $term)->orWhere('contractor_payment_ref', 'like', $term)
                ->orWhereHas('contractor', fn (Builder $contractor) => $contractor->where('name', 'like', $term)->orWhere('clab_id', 'like', $term))))
            ->latest('opened_at')->latest('id')->paginate(15);
    }

    public function render(): View
    {
        return view('livewire.green-cards.index');
    }
}
