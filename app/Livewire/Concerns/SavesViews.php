<?php

namespace App\Livewire\Concerns;

use Flux\Flux;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

/**
 * Saved views on a list page: the search and filters in use, under a name, to apply again in one click. The page
 * names the properties a view keeps (savedViewFields()), shows the views beside its Filters button with
 * <x-saved-views /> and the naming modal with <x-save-view-modal />. Prototype: kept in the session, apart for
 * each page.
 */
trait SavesViews
{
    /** Name typed into the "Save view" modal. */
    public string $viewName = '';

    /** @return list<string> the properties a saved view keeps: the page's search and filters */
    abstract protected function savedViewFields(): array;

    /** Every filter back to its default, from the first page. */
    abstract public function clearFilters(): void;

    public function saveView(): void
    {
        $this->validate(['viewName' => ['required', 'string', 'max:40']], [], ['viewName' => 'view name']);

        session([$this->savedViewsKey() => [
            ...$this->savedViews,
            ['id' => (string) Str::ulid(), 'name' => trim($this->viewName), 'filters' => $this->currentViewFilters()],
        ]]);

        $this->reset('viewName');
        unset($this->savedViews);
        Flux::modal('save-view')->close();
    }

    public function applyView(string $id): void
    {
        $view = collect($this->savedViews)->firstWhere('id', $id);

        if ($view) {
            $this->clearFilters();
            $this->fill(array_intersect_key($view['filters'], array_flip($this->savedViewFields())));
        }
    }

    public function deleteView(string $id): void
    {
        session([$this->savedViewsKey() => collect($this->savedViews)->reject(fn (array $view): bool => $view['id'] === $id)->values()->all()]);
        unset($this->savedViews);
    }

    /** @return list<array{id: string, name: string, filters: array<string, mixed>}> */
    #[Computed]
    public function savedViews(): array
    {
        return session($this->savedViewsKey(), []);
    }

    /** The saved view whose filters match the current ones exactly, if any. */
    #[Computed]
    public function activeViewId(): ?string
    {
        return collect($this->savedViews)->firstWhere('filters', $this->currentViewFilters())['id'] ?? null;
    }

    /** @return array<string, mixed> each property a saved view keeps => its value now */
    protected function currentViewFilters(): array
    {
        return collect($this->savedViewFields())->mapWithKeys(fn (string $field): array => [$field => $this->{$field}])->all();
    }

    private function savedViewsKey(): string
    {
        return 'saved_views.'.static::class;
    }
}
