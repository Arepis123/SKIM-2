<?php

namespace App\Support;

use App\Models\PermitRenewal;
use App\Models\PermitRenewalWorker;
use App\Models\Receipt;
use App\Models\VdrBatch;
use App\Models\Worker;
use Illuminate\Support\Collection;

/**
 * What a payment advice issued by Operation, in Renewal or VDR, is for, and so the fees it asks for. Staff can't key in
 * or change a fee there: SKIM takes the workers and their country from the application (or from Labour, before there is a
 * renewal), and works out the payment type's usual fees at the rates in Configuration > Finance. Workers whose new permit
 * is for year 11 or above have their own admin fee and levy. Staff only say what the records don't (OPTIONS). When SKIM
 * can't tell the fees, problem() says why.
 */
class AdvisedWork
{
    /** The modules Operation issue payment advices in, and the payment types of each: a VDR batch's goes by its workers' type (ofBatch). */
    public const PAYMENT_TYPES = ['renewal' => ['renewal_permit'], 'vdr' => ['vdr_outsource', 'vdr_case']];

    /**
     * What staff may add to a renewal's fees, each at its set rate, as legacy's receipts had them (Jun to Dec 2026):
     * fees: those added; without: those not charged then; country: only for workers from there.
     */
    public const OPTIONS = [
        'special_pass' => ['label' => 'Special Pass', 'text' => 'The permits have expired: adds the Special Pass and its processing fee.',
            'fees' => ['jim_special_pass', 'special_pass_processing']],
        'special_quota' => ['label' => 'Special quota workers', 'text' => 'They came under the special quota for Bangladesh: the FOMEMA fees in place of the admin fee.',
            'fees' => ['fomema_medical', 'fomema_processing'], 'without' => ['renewal_admin', 'renewal_admin_year_11'], 'country' => 'Bangladesh'],
        'fomema' => ['label' => 'FOMEMA', 'text' => 'CLAB registers them for FOMEMA: adds the medical and its processing fee.',
            'fees' => ['fomema_medical', 'fomema_processing']],
    ];

    /** VDR countries whose workers also pay a fee with no set rate, so only Finance can say how much. */
    private const FINANCE_ONLY = ['Indonesia' => 'a recruitment fee'];

    /**
     * @param  list<int>  $workerIds  in Labour
     * @param  ?string  $problem  why the fees can't be told from the workers
     */
    private function __construct(
        public readonly string $paymentType,
        public readonly int $workersCount,
        public readonly ?string $country,
        public readonly bool $fromYear11 = false,
        public readonly array $workerIds = [],
        private readonly ?string $problem = null,
    ) {}

    public static function ofRenewal(PermitRenewal $renewal): self
    {
        return self::toRenew($renewal->workers->loadMissing('labourWorker')->toBase()->map(fn (PermitRenewalWorker $worker): array => [
            'id' => $worker->worker_id, 'name' => $worker->name, 'nationality' => $worker->nationality,
            // Keyed in with no date of entry: its record may have one by now
            'year' => $worker->renewal_year ?? ($worker->labourWorker ? PermitRenewal::renewalYearFor($worker->labourWorker) : null),
        ]));
    }

    /** Before there is a renewal. @param  Collection<int, Worker>  $workers */
    public static function ofWorkers(Collection $workers): self
    {
        return self::toRenew($workers->toBase()->map(fn (Worker $worker): array => [
            'id' => $worker->id, 'name' => $worker->name, 'nationality' => $worker->nationality, 'year' => PermitRenewal::renewalYearFor($worker),
        ]));
    }

    public static function ofBatch(VdrBatch $batch): self
    {
        return self::ofNewWorkers($batch->workorder->isOutsource() ? 'vdr_outsource' : 'vdr_case', $batch->workers->where('is_ptm', false)->count(), $batch->country);
    }

    /** Before there is a VDR batch: they aren't in SKIM, so staff say which VDR payment type, how many, and from which country. */
    public static function ofNewWorkers(string $paymentType, int $count, ?string $country): self
    {
        return new self($paymentType, $count, $country ?: null, problem: match (true) {
            $count < 1 => 'There are no workers yet.',
            isset(self::FINANCE_ONLY[$country]) => "Workers from {$country} also pay ".self::FINANCE_ONLY[$country].', which has no set rate, so Finance issue their payment advice.',
            default => null,
        });
    }

    /** @param  Collection<int, array{id: ?int, name: string, nationality: ?string, year: ?int}>  $workers */
    private static function toRenew(Collection $workers): self
    {
        $countries = $workers->pluck('nationality')->map(fn (?string $country): string => (string) $country)->unique()->values();
        $noYear = $workers->whereNull('year')->pluck('name');
        $year11 = $workers->where('year', '>', 10)->count();

        return new self('renewal_permit', $workers->count(), $countries->first() ?: null, $year11 > 0, $workers->pluck('id')->filter()->values()->all(), match (true) {
            $workers->isEmpty() => 'There are no workers yet.',
            $countries->contains('') => 'Some of the workers have no nationality on record. Key it in in Labour > Edit Worker first.',
            $countries->count() > 1 => 'The workers are from '.$countries->join(', ', ' and ').'. A payment advice is for one country, as an application is.',
            $noYear->isNotEmpty() => $noYear->take(3)->join(', ', ' and ').($noYear->count() > 3 ? ' and '.($noYear->count() - 3).' more' : '')
                .' '.($noYear->count() === 1 ? 'has' : 'have').' no date of entry on record, so SKIM can\'t tell the normal rate from the year 11 one. Key it in in Labour > Edit Worker first.',
            $year11 > 0 && $year11 < $workers->count() => 'Some of the workers are in year 10 or below and others in year 11 or above, which have different rates. A payment advice is for one of them, as an application is.',
            default => null,
        });
    }

    /** Why SKIM can't work out the fees, or null. */
    public function problem(): ?string
    {
        if ($this->problem !== null) {
            return $this->problem;
        }

        $missing = array_diff($this->fees(), array_keys($this->lines()));

        return $missing === [] ? null : 'SKIM has no rate for '.collect($missing)->map(fn (string $fee): string => ReceiptFees::fullLabel($fee))->join(', ', ' and ')
            ." for workers from {$this->country}. A Super Admin sets it in Configuration > Finance.";
    }

    /** @return array<string, array{label: string, text: string, fees: list<string>}> the OPTIONS for this work */
    public function options(): array
    {
        return $this->paymentType !== 'renewal_permit' ? []
            : array_filter(self::OPTIONS, fn (array $option): bool => ! isset($option['country']) || $option['country'] === $this->country);
    }

    /**
     * @param  list<string>  $options  the OPTIONS staff ticked
     * @return list<string>
     */
    public function fees(array $options = []): array
    {
        $fees = Receipt::usualFees($this->paymentType, $this->country);
        if ($this->fromYear11) {
            $fees = array_map(fn (string $fee): string => ReceiptFees::FROM_YEAR_11[$fee] ?? $fee, $fees);
        }

        foreach (array_intersect_key($this->options(), array_flip($options)) as $option) {
            $fees = [...array_diff($fees, $option['without'] ?? []), ...$option['fees']];
        }

        return array_values(array_unique($fees));
    }

    /**
     * The fees with what each comes to today, for the payment advice's lines.
     *
     * @param  list<string>  $options
     * @return array<string, array{amount: string, sst: string, description: null}>
     */
    public function lines(array $options = []): array
    {
        $rates = ReceiptFees::current();

        return collect($this->fees($options))
            ->mapWithKeys(fn (string $fee): array => [$fee => $rates->suggest($fee, $this->workersCount, $this->country)])
            ->filter()
            ->map(fn (array $line): array => $line + ['description' => null])
            ->all();
    }

    /** Whether an advice asks for these workers' fees: as many, from the same country. */
    public function matches(int|string|null $workersCount, ?string $country): bool
    {
        return (int) $workersCount === $this->workersCount && $country === $this->country;
    }

    /** "3 workers from Myanmar". */
    public function label(): string
    {
        return number_format($this->workersCount).' '.str('worker')->plural($this->workersCount).($this->country ? " from {$this->country}" : '');
    }
}
