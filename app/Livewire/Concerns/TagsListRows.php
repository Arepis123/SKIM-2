<?php

namespace App\Livewire\Concerns;

use App\Models\Tag;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * A list page's colour tags (Tag), each user's own: the tag filter (x-tag-filter), the dots beside each row's number
 * (x-tag-dots with myTags), the Tag submenu in each row's menu (x-tag-menu on rowTags), and, filtered by a colour,
 * "Remove Red from these 37" (x-remove-tag-button and x-remove-tag-modal). The page puts "tag" in its filters, applies
 * it in filteredRecords() with the model's taggedBy scope, and calls fillRowTags() when it renders.
 */
trait TagsListRows
{
    /** A Tag::COLORS key: the records the user tagged with that colour. */
    #[Url(except: '')]
    public string $tag = '';

    /** @var array<int, list<string>> the colours the user tagged each record on this page with, for its Tag menu */
    public array $rowTags = [];

    /** The list's records with every filter on, before paging. */
    abstract protected function filteredRecords(): Builder;

    /** The page of records shown. */
    abstract protected function shownRecords(): LengthAwarePaginator;

    /** A row's Tag menu: the user ticks or unticks a colour, or removes them all (their own tags on that record). */
    public function updatedRowTags(mixed $colors, int|string $key): void
    {
        $recordId = (int) explode('.', (string) $key)[0];
        abort_unless($this->filteredRecords()->getModel()->newQuery()->whereKey($recordId)->exists(), 404);
        $this->validate(["rowTags.{$recordId}" => ['array'], "rowTags.{$recordId}.*" => [Rule::in(array_keys(Tag::COLORS))]]);

        Tag::set(auth()->user(), $this->tagType(), $recordId, $this->rowTags[$recordId]);
    }

    /**
     * Filtered by a colour, "Remove Red from these 37": the user's own tag of that colour comes off every record the
     * list shows, on every page (their other colours, and other people's tags, stay). The list then shows all again.
     */
    public function removeTag(): void
    {
        abort_unless(isset(Tag::COLORS[$this->tag]), 400);

        $records = $this->filteredRecords();
        $key = $records->getModel()->getQualifiedKeyName();
        $removed = Tag::removeFrom(auth()->user(), $this->tagType(), $this->tag, $records->select($key)->pluck($key));

        Flux::modal('remove-tag')->close();
        Flux::toast(variant: 'success', text: Tag::COLORS[$this->tag]." removed from {$removed} ".str(Tag::TYPES[$this->tagType()]['noun'])->plural($removed).'.');
        $this->tag = '';
        $this->resetPage();
    }

    /** @return array<int, list<string>> the colours the user tagged this page's records with, by record id */
    #[Computed]
    public function myTags(): array
    {
        return Tag::byRecord(auth()->user(), $this->tagType(), $this->shownRecords()->pluck('id'));
    }

    /** Each row's Tag menu starts from the user's own tags on it. */
    protected function fillRowTags(): void
    {
        $this->rowTags = collect($this->shownRecords()->items())->mapWithKeys(fn ($record): array => [$record->id => $this->myTags[$record->id] ?? []])->all();
    }

    /** The Tag::TYPES key of the records the list shows. */
    private function tagType(): string
    {
        return $this->filteredRecords()->getModel()::tagType();
    }
}
