<?php

namespace App\Livewire\Concerns;

use App\Models\Contractor;
use App\Models\PaymentAdvice;
use App\Models\Receipt;
use App\Support\OptionLists;
use App\Support\ReceiptFees;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;

/**
 * The fees on a payment advice's or a receipt's form (finance/partials/fees), as on legacy's Payment Receipt form. The
 * payment type brings the fees it usually covers, each worked out from the number of workers and their country
 * (ReceiptFees). Staff take fees away, add others, and key over any amount: one keyed over is theirs, and no longer
 * follows the workers. Its optional fees (a renewal's Special Pass and compound) are there too, but empty: one left empty
 * isn't charged. The form has editing(): the advice or receipt being corrected, or null for a new one.
 */
trait KeysInFees
{
    use SearchesContractors;

    /** The levies of a renewal, each with an admin fee of its own (ReceiptFees::FROM_YEAR_11). */
    public const LEVIES = ['normal' => 'Normal', 'year_11' => 'Year 11 and above'];

    public string $paymentType = '';

    /** A LEVIES key, as the fees are now (followLevy); null with both levies, or neither. */
    public ?string $levy = null;

    /** The payer, if a contractor (or CLAB). */
    public ?string $contractorId = null;

    /** What is typed in the contractor picker. */
    public string $contractorSearch = '';

    public string $workersCount = '';

    public ?string $country = null;

    /** @var array<string, array{amount: string, sst: string, description: string, auto: bool}> by fee; auto: worked out by SKIM, not keyed in */
    public array $lines = [];

    /** The fee being picked in Add a fee. */
    public ?string $addFee = null;

    /** @return Collection<int, Contractor> */
    #[Computed]
    public function contractorOptions(): Collection
    {
        return $this->contractorOptionsFor(Contractor::includingClab(), $this->contractorSearch, (string) $this->contractorId);
    }

    /** The rates now; an advice or receipt being corrected keeps the SST rate it was issued at. */
    #[Computed]
    public function fees(): ReceiptFees
    {
        return $this->editing ? ReceiptFees::current()->withSst((float) $this->editing->sst_percent) : ReceiptFees::current();
    }

    /** The type kept to choose even if it is an old one: that of the advice or receipt being corrected. */
    protected function typeToKeep(): ?string
    {
        return $this->editing?->payment_type;
    }

    /** @return array<string, array<string, mixed>> the payment types to choose from (Receipt::types) */
    public function paymentTypes(): array
    {
        return Receipt::types($this->typeToKeep());
    }

    /** A new one gets the type's usual fees in place of the last type's, and its optional ones empty; fees staff keyed in stay. */
    public function updatedPaymentType(): void
    {
        if ($this->editing === null) {
            $this->lines = array_filter($this->lines, fn (array $line): bool => ! $line['auto'] && (string) $line['amount'] !== '');
            foreach (Receipt::usualFees($this->paymentType, $this->country) as $fee) {
                $this->lines[$fee] ??= $this->suggestedLine($fee);
            }
            foreach (Receipt::TYPES[$this->paymentType]['optional'] ?? [] as $fee) {
                $this->lines[$fee] ??= ['amount' => '', 'sst' => '', 'description' => '', 'auto' => false];
            }
        }
        $this->followLevy();
        $this->resetValidation();
    }

    /** Only a renewal has the choice: the workers' levy, and with it their admin fee, go by the year of their new permit. */
    public function hasLevyChoice(): bool
    {
        return $this->paymentType === 'renewal_permit';
    }

    /** The other levy, and its admin fee, in place of what is there. */
    public function updatedLevy(): void
    {
        if ($this->hasLevyChoice() && isset(self::LEVIES[$this->levy])) {
            foreach (ReceiptFees::FROM_YEAR_11 as $normal => $fromYear11) {
                [$leave, $take] = $this->levy === 'normal' ? [$fromYear11, $normal] : [$normal, $fromYear11];
                if (isset($this->lines[$leave]) || $normal === 'jim_levy') {
                    $this->lines[$take] ??= $this->suggestedLine($take);
                }
                unset($this->lines[$leave]);
            }
            $this->resetValidation();
        }
        $this->followLevy();
    }

    private function followLevy(): void
    {
        $this->levy = match ([isset($this->lines['jim_levy']), isset($this->lines['jim_levy_year_11'])]) {
            [true, false] => 'normal',
            [false, true] => 'year_11',
            default => null,
        };
    }

    public function updatedWorkersCount(): void
    {
        $this->workOutAgain();
    }

    public function updatedCountry(): void
    {
        $this->followCountry();
        $this->workOutAgain();
    }

    /**
     * On a new one whose type's usual fees depend on the country (VDR): those only another country's workers have go,
     * unless keyed over, and this one's come. Those they all have stay as staff left them.
     */
    private function followCountry(): void
    {
        $byCountry = Receipt::TYPES[$this->paymentType]['by_country'] ?? [];
        if ($this->editing !== null || $byCountry === []) {
            return;
        }

        $lists = [Receipt::usualFees($this->paymentType), ...array_values($byCountry)];
        $usual = Receipt::usualFees($this->paymentType, $this->country);

        foreach (array_diff(array_unique(array_merge(...$lists)), array_intersect(...$lists)) as $fee) {
            if (in_array($fee, $usual, true)) {
                $this->lines[$fee] ??= $this->suggestedLine($fee);
            } elseif ($this->lines[$fee]['auto'] ?? false) {
                unset($this->lines[$fee]);
            }
        }
    }

    /** The amounts SKIM worked out follow the workers and their country. */
    private function workOutAgain(): void
    {
        foreach ($this->lines as $fee => $line) {
            if ($line['auto'] ?? false) {
                $this->lines[$fee] = $this->suggestedLine($fee);
            }
        }
    }

    /** An amount or its SST keyed over: the SST follows a new amount, and can then be keyed over too. */
    public function updatedLines(mixed $value, ?string $key = null): void
    {
        [$fee, $field] = explode('.', (string) $key) + ['', ''];

        if (! in_array($field, ['amount', 'sst'], true) || ! isset($this->lines[$fee]) || ReceiptFees::find($fee) === null) {
            return;
        }

        $this->lines[$fee]['auto'] = false;
        if ($field === 'amount') {
            $this->lines[$fee]['sst'] = is_numeric($value) ? $this->fees->sstOn($fee, $value) : '';
        }
        $this->resetValidation(["lines.{$fee}.amount", "lines.{$fee}.sst"]);
    }

    public function updatedAddFee(): void
    {
        if ($this->addFee !== null && ReceiptFees::find($this->addFee) !== null) {
            $this->lines[$this->addFee] ??= $this->suggestedLine($this->addFee);
            $this->resetValidation('lines');
            $this->followLevy();
        }
        $this->addFee = null;
    }

    public function removeLine(string $fee): void
    {
        unset($this->lines[$fee]);
        $this->followLevy();
        $this->resetValidation(["lines.{$fee}.amount", "lines.{$fee}.sst", "lines.{$fee}.description"]);
    }

    /** Back to the amount SKIM works out, for a fee keyed over. */
    public function useSuggested(string $fee): void
    {
        if (isset($this->lines[$fee])) {
            $this->lines[$fee] = ['description' => $this->lines[$fee]['description'] ?? ''] + $this->suggestedLine($fee);
            $this->resetValidation(["lines.{$fee}.amount", "lines.{$fee}.sst"]);
        }
    }

    /** @return array{amount: string, sst: string, description: string, auto: bool} */
    private function suggestedLine(string $fee): array
    {
        return ($this->suggestion($fee) ?? ['amount' => '', 'sst' => '']) + ['description' => '', 'auto' => true];
    }

    /** @return ?array{amount: string, sst: string} what SKIM works the fee out as now, or null when it can't */
    public function suggestion(string $fee): ?array
    {
        return $this->fees->suggest($fee, ctype_digit(trim($this->workersCount)) ? (int) $this->workersCount : null, $this->country ?: null);
    }

    /** @return array<string, list<string>> its fees under whom each is paid to, in the order of legacy's form */
    public function lineGroups(): array
    {
        $groups = [];
        foreach (array_intersect(array_keys(ReceiptFees::all()), array_keys($this->lines)) as $fee) {
            $groups[ReceiptFees::payeeLabel($fee)][] = $fee;
        }

        return $groups;
    }

    /** @return array<string, array<string, string>> the fees not on it yet, for Add a fee: payee => fee => label */
    public function feesToAdd(): array
    {
        $groups = [];
        foreach (array_diff_key(ReceiptFees::all(), $this->lines) as $fee => $about) {
            if (ReceiptFees::isCharged($fee)) {
                $groups[ReceiptFees::payeeLabel($fee)][$fee] = $about['label'];
            }
        }

        return $groups;
    }

    /** An optional fee of the payment type with nothing keyed in: not charged, so not on what is saved. */
    public function isLeftOut(string $fee): bool
    {
        $line = $this->lines[$fee];

        return in_array($fee, Receipt::TYPES[$this->paymentType]['optional'] ?? [], true)
            && in_array((string) $line['amount'], ['', '0', '0.00'], true) && trim((string) $line['description']) === '';
    }

    /** Whether it has a fee whose label doesn't say what it is for: staff say so in the remarks. */
    public function hasOtherFees(): bool
    {
        return isset($this->lines['other_fees']) || isset($this->lines['other_charges']);
    }

    // ----- Saving -----

    /** From the browser: only SKIM's own fees, each with its parts. */
    private function cleanLines(): void
    {
        $this->lines = collect($this->lines)->only(array_keys(ReceiptFees::all()))
            ->map(fn (mixed $line): array => array_intersect_key((array) $line, ['amount' => 0, 'sst' => 0, 'description' => 0, 'auto' => 0]) + ['amount' => '', 'sst' => '', 'description' => '', 'auto' => false])
            ->all();
    }

    /**
     * The rules for the payment type, the payer, the workers and the fees (cleanLines first), with their messages and
     * the fields' names.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>, 2: array<string, string>}
     */
    private function feeRules(): array
    {
        $type = Receipt::TYPES[$this->paymentType] ?? [];
        $money = $this->moneyRules();
        $rules = [
            'paymentType' => ['required', Rule::in(array_keys($this->paymentTypes()))],
            'contractorId' => ['nullable', Rule::exists('contractors', 'id')],
            'workersCount' => [Rule::requiredIf($type['workers'] ?? false), 'nullable', 'integer', 'min:1', 'max:100000'],
            'country' => [Rule::requiredIf($type['country'] ?? false), 'nullable', Rule::in(OptionLists::values('nationalities', $this->editing?->country))],
            'lines' => ['required', 'array', function (string $attribute, array $lines, Closure $fail): void {
                if ($this->charged() === []) {
                    $fail('Key in the amount of at least one fee.');
                }
            }],
        ];
        $messages = ['lines.required' => 'Add at least one fee.'];
        $names = ['paymentType' => 'payment type', 'contractorId' => 'contractor', 'workersCount' => 'number of workers'];

        foreach (array_keys($this->charged()) as $fee) {
            $label = '“'.ReceiptFees::label($fee).'”';
            $rules["lines.{$fee}.amount"] = ['required', ...$money, 'gt:0'];
            $rules["lines.{$fee}.sst"] = ['nullable', ...$money, 'min:0'];
            $rules["lines.{$fee}.description"] = ['nullable', 'string', 'max:255'];
            $messages["lines.{$fee}.amount.required"] = 'Key in the amount, or remove this fee.';
            $names += ["lines.{$fee}.amount" => "{$label} amount", "lines.{$fee}.sst" => "{$label} SST", "lines.{$fee}.description" => "{$label} description"];
        }

        return [$rules, $messages, $names];
    }

    /** @return array<string, array{amount: string, sst: string, description: string, auto: bool}> the fees without those left empty */
    private function charged(): array
    {
        return array_filter($this->lines, fn (string $fee): bool => ! $this->isLeftOut($fee), ARRAY_FILTER_USE_KEY);
    }

    /** @return list<string> */
    private function moneyRules(): array
    {
        return ['numeric', 'decimal:0,2', 'max:9999999'];
    }

    /** @return array<string, mixed> the columns for what these fields hold */
    private function feeDetails(): array
    {
        return [
            'payment_type' => $this->paymentType,
            'contractor_id' => $this->contractorId ? (int) $this->contractorId : null,
            'workers_count' => $this->workersCount !== '' ? (int) $this->workersCount : null,
            'country' => $this->country ?: null,
        ];
    }

    /** @return array<string, array{amount: string, sst: string, description: ?string}> the fees to save */
    private function linesToSave(): array
    {
        return array_map(fn (array $line): array => [
            'amount' => ReceiptFees::rm(ReceiptFees::sen($line['amount'])),
            'sst' => ReceiptFees::rm(ReceiptFees::sen($line['sst'])),
            'description' => trim($line['description']) ?: null,
        ], $this->charged());
    }

    /** The fields filled in from an advice or receipt, its amounts as they are on it. */
    private function fillFees(Receipt|PaymentAdvice $from): void
    {
        $this->paymentType = $from->payment_type;
        $this->contractorId = $from->contractor_id ? (string) $from->contractor_id : null;
        $this->workersCount = (string) $from->workers_count;
        $this->country = $from->country;
        $this->lines = $from->lines->mapWithKeys(fn ($line): array => [$line->fee => [
            'amount' => $line->amount, 'sst' => $line->sst, 'description' => (string) $line->description, 'auto' => false,
        ]])->all();
        $this->followLevy();
    }
}
