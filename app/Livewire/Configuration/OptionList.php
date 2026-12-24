<?php

namespace App\Livewire\Configuration;

use App\Livewire\Concerns\SuperAdminOnly;
use App\Models\ActivityLog;
use App\Models\ListOption;
use App\Support\OptionLists;
use App\Support\SortOrder;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Configuration: one list (App\Support\OptionLists), such as Labour > Nationalities. Super Admin add values, put them
 * in order (drag, or Move up and Move down) and hide one from new choices.
 *
 * Records save the value itself, so only a value no record has yet can be renamed, regrouped or deleted; one in use
 * is hidden instead, and its records keep it. In a coded list records save the code, so a name can change at any
 * time but a code in use can't. In a list of suggestions (special pass reasons) any value can be renamed, and the
 * records that have it are renamed with it, in one Activity Logs entry on the value saying how many. A locked value
 * (one SKIM's own code sets or looks for) is only put in order.
 */
class OptionList extends Component
{
    use SuperAdminOnly;

    #[Locked]
    public string $list = '';

    public string $newValue = '';

    public string $newCode = '';

    public string $newGroup = '';

    /** The value in the Edit modal, or null. */
    public ?int $editingId = null;

    public string $editValue = '';

    public string $editCode = '';

    public string $editGroup = '';

    public function mount(string $list): void
    {
        abort_unless(OptionLists::find($list) !== null, 404);

        $this->list = $list;
        $this->newGroup = (string) array_key_first($this->meta['groups'] ?? []);
    }

    /** @return array{area: string, label: string, item: string, description: string, used_in: array<string, string>, code?: int, groups?: array<string, string>, group_label?: string, locked?: array<string, string>, suggestions?: bool} */
    #[Computed]
    public function meta(): array
    {
        return OptionLists::find($this->list);
    }

    /** @return Collection<int, ListOption> */
    #[Computed]
    public function options(): Collection
    {
        return ListOption::inList($this->list)->get();
    }

    /** @return array<string, int> */
    #[Computed]
    public function usage(): array
    {
        return OptionLists::usage($this->list);
    }

    #[Computed]
    public function editing(): ?ListOption
    {
        return $this->editingId ? $this->option($this->editingId) : null;
    }

    public function isCoded(): bool
    {
        return isset($this->meta['code']);
    }

    public function isGrouped(): bool
    {
        return isset($this->meta['groups']);
    }

    /** Only suggestions: a value in use may be renamed too, and its records with it. */
    public function isSuggestions(): bool
    {
        return $this->meta['suggestions'] ?? false;
    }

    /** How many records have this value (its code, in a coded list). */
    public function timesUsed(ListOption $option): int
    {
        return $this->usage[mb_strtolower((string) ($this->isCoded() ? $option->code : $option->value))] ?? 0;
    }

    /** Why this value can't be changed (SKIM sets or looks for it), or null. */
    public function lockedBecause(ListOption $option): ?string
    {
        return OptionLists::lockedBecause($this->list, $option->value);
    }

    /** Whether the Edit modal has anything to change: a coded list's name and a suggestion always do, otherwise only an unused value. */
    public function isEditable(ListOption $option): bool
    {
        return ! $this->lockedBecause($option) && ($this->isCoded() || $this->isSuggestions() || $this->timesUsed($option) === 0);
    }

    public function add(): void
    {
        $this->newValue = Str::squish($this->newValue);
        $this->newCode = Str::upper(Str::squish($this->newCode));
        $this->validate($this->fieldRules('new'), attributes: $this->fieldNames('new'));

        ListOption::create([
            'list' => $this->list,
            'code' => $this->isCoded() ? $this->newCode : null,
            'value' => $this->newValue,
            'counts_as' => $this->isGrouped() ? $this->newGroup : null,
            'sort_order' => (int) ListOption::where('list', $this->list)->max('sort_order') + 1,
        ]);

        Flux::toast(variant: 'success', text: "Added {$this->newValue}.");
        $this->reset('newValue', 'newCode');
        unset($this->options);
    }

    public function startEdit(int $id): void
    {
        $option = $this->option($id);

        if (! $this->mayEdit($option)) {
            return;
        }

        $this->resetForm();
        $this->editingId = $option->id;
        $this->editValue = $option->value;
        $this->editCode = (string) $option->code;
        $this->editGroup = (string) $option->counts_as;
        Flux::modal('option-edit')->show();
    }

    /**
     * Saves the Edit modal. A code in use stays as it is: only the name changes. A suggestion in use is renamed on
     * the records that have it too, as the modal warns.
     */
    public function saveEdit(): void
    {
        $option = $this->option((int) $this->editingId);

        if (! $this->mayEdit($option)) {
            Flux::modal('option-edit')->close();
            $this->resetForm();

            return;
        }

        $used = $this->timesUsed($option);
        $codeLocked = $used > 0;
        $previous = $option->value;

        if ($codeLocked) {
            $this->editCode = (string) $option->code;
        }

        $this->editValue = Str::squish($this->editValue);
        $this->editCode = Str::upper(Str::squish($this->editCode));
        $this->validate($this->fieldRules('edit', $option->id), attributes: $this->fieldNames('edit'));

        $renamesRecords = $this->isSuggestions() && $used > 0 && $this->editValue !== $previous;

        DB::transaction(function () use ($option, $codeLocked, $renamesRecords, $previous): void {
            $option->update(array_filter([
                'value' => $this->editValue,
                'code' => $this->isCoded() && ! $codeLocked ? $this->editCode : null,
                'counts_as' => $this->isGrouped() ? $this->editGroup : null,
            ], fn (?string $value): bool => $value !== null));

            if ($renamesRecords) {
                $renamed = 0;

                foreach ($this->meta['used_in'] as $table => $column) {
                    $renamed += DB::table($table)->where($column, $previous)->update([$column => $this->editValue]);
                }

                $records = implode(', ', array_map(fn (string $table): string => str_replace('_', ' ', $table), array_keys($this->meta['used_in'])));
                ActivityLog::recordAction('updated', "Renamed “{$previous}” to “{$this->editValue}” on {$renamed} past ".Str::plural('record', $renamed)." ({$records}).", $option);
            }
        });

        Flux::modal('option-edit')->close();
        Flux::toast(variant: 'success', text: $renamesRecords
            ? "Renamed {$previous} to {$option->value}, on {$used} past ".Str::plural('record', $used).' too.'
            : "Saved {$option->value}.");
        unset($this->usage);
        $this->resetForm();
        unset($this->options);
    }

    /** Hides a value from new choices, or offers it again. */
    public function toggle(int $id): void
    {
        $option = $this->option($id);

        if ($reason = $this->lockedBecause($option)) {
            Flux::toast(variant: 'warning', text: "Can't hide {$option->value}: {$reason}");

            return;
        }

        $option->update(['is_active' => ! $option->is_active]);

        Flux::toast(text: $option->is_active ? "{$option->value} is a choice again." : "{$option->value} is hidden from new choices.");
        unset($this->options);
    }

    public function delete(int $id): void
    {
        $option = $this->option($id);

        if ($reason = $this->lockedBecause($option)) {
            Flux::toast(variant: 'warning', text: "Can't delete {$option->value}: {$reason}");

            return;
        }

        if (! $this->isUnused($option, 'delete')) {
            return;
        }

        $option->delete();
        Flux::toast(text: "Deleted {$option->value}.");
        unset($this->options);
    }

    /** Puts a value at a new place, counted from 0: dragged there (wire:sort), or Move up and Move down. */
    public function move(int $id, int $position): void
    {
        SortOrder::move(ListOption::inList($this->list), $id, $position);
        unset($this->options);
    }

    public function resetForm(): void
    {
        $this->reset('editingId', 'editValue', 'editCode', 'editGroup');
        $this->resetValidation();
        unset($this->editing);
    }

    private function option(int $id): ListOption
    {
        return ListOption::where('list', $this->list)->findOrFail($id);
    }

    /** Says why a value can't be edited (locked, or in use in a list that is neither coded nor suggestions), or returns true. */
    private function mayEdit(ListOption $option): bool
    {
        if ($reason = $this->lockedBecause($option)) {
            Flux::toast(variant: 'warning', text: "Can't change {$option->value}: {$reason}");

            return false;
        }

        return $this->isCoded() || $this->isSuggestions() || $this->isUnused($option, 'change');
    }

    /** Whether no record has this value yet; otherwise says why it can't $action it and suggests hiding it. */
    private function isUnused(ListOption $option, string $action): bool
    {
        $used = $this->timesUsed($option);

        if ($used > 0) {
            Flux::toast(variant: 'warning', text: "Can't {$action} {$option->value}: {$used} ".Str::plural('record', $used).($used === 1 ? ' has' : ' have').' it. Hide it instead.');
        }

        return $used === 0;
    }

    /**
     * Rules for the Add form ($prefix "new") or the Edit modal ("edit"); names and codes are unique in the list.
     *
     * @return array<string, list<mixed>>
     */
    private function fieldRules(string $prefix, ?int $ignoreId = null): array
    {
        $unique = fn (string $column) => Rule::unique('list_options', $column)->where('list', $this->list)->ignore($ignoreId);
        $rules = [$prefix.'Value' => ['required', 'string', 'max:100', $unique('value')]];

        if ($this->isCoded()) {
            $rules[$prefix.'Code'] = ['required', 'string', 'max:'.$this->meta['code'], 'regex:/^[A-Z0-9]+$/', $unique('code')];
        }

        if ($this->isGrouped()) {
            $rules[$prefix.'Group'] = ['required', Rule::in(array_keys($this->meta['groups']))];
        }

        return $rules;
    }

    /** @return array<string, string> */
    private function fieldNames(string $prefix): array
    {
        return [
            $prefix.'Value' => $this->meta['item'],
            $prefix.'Code' => 'code',
            $prefix.'Group' => Str::lower($this->meta['group_label'] ?? 'group'),
        ];
    }

    public function render()
    {
        return view('livewire.configuration.option-list');
    }
}
