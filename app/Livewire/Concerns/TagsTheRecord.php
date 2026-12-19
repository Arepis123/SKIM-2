<?php

namespace App\Livewire\Concerns;

use App\Models\Tag;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * A record's page: the user tags it with colours for themselves, as in the Mac's Finder (Tag), from the Tag submenu
 * of its More actions menu (x-tag-menu on "tags"), shown as dots beside its number (x-tag-dots). It changes nothing
 * on the record, so it works at any stage, done or not, and for view-only users: put "tags" in viewOnlyProperties.
 */
trait TagsTheRecord
{
    /** @var list<string> the colours the user tagged it with (Tag::COLORS keys) */
    public array $tags = [];

    /** The record on this page (its model uses HasTags). */
    abstract protected function taggedRecord(): Model;

    public function mountTagsTheRecord(): void
    {
        $record = $this->taggedRecord();
        $this->tags = Tag::colorsOf(auth()->user(), $record::tagType(), $record->getKey());
    }

    /** The user ticked or unticked a colour, or removed them all. */
    public function updatedTags(): void
    {
        $this->validate(['tags' => ['array'], 'tags.*' => [Rule::in(array_keys(Tag::COLORS))]]);

        $record = $this->taggedRecord();
        Tag::set(auth()->user(), $record::tagType(), $record->getKey(), $this->tags);
        $this->tags = Tag::colorsOf(auth()->user(), $record::tagType(), $record->getKey());
    }
}
