<?php

namespace App\Support;

use App\Models\Contractor;
use App\Models\ListOption;
use App\Models\Setting;

/**
 * The fees an official receipt can cover (Finance > Receipts), under whom each is paid to, as on legacy's Payment
 * Receipt form, and what each comes to for a number of workers from one country. Super Admin keep the rates in
 * Configuration > Finance; they start from what legacy's receipts charged in Dec 2026. A receipt keeps its own amounts,
 * so a new rate changes only the receipts made after it.
 *
 * Each fee has its "label" ("printed": as legacy's receipt has it, where that is shorter; "advised": as a payment advice has
 * it, where the label needs its payee beside it to be understood), who it is paid to ("payee"),
 * whether it has SST ("sst": CLAB's own service tax, but for insurance the insurer's, sstIsClabs), whether it is no longer
 * charged ("old": only on receipts already issued), and one of:
 *  - "rate": so much a worker, kept in Configuration > Finance > Receipt Fees;
 *  - "country": so much a worker by nationality, a list_options column (Configuration > Finance > Fees by Country, and
 *    Labour > Cancel Permit Fees);
 *  - "fixed": one amount, however many workers (a contractor's membership term);
 *  - "premium": worked out in its own way (insurance);
 * or none, for one with no set amount, which staff key in. "describe": the label doesn't say what it is for, so staff do.
 */
class ReceiptFees
{
    /** Whom each fee is paid to, in the order of legacy's form. */
    public const PAYEES = [
        'clab' => 'CLAB (with SST)',
        'renewal_permit' => 'Renewal permit',
        'contractor_registration' => 'Contractor registration',
        'contractor_renewal' => 'Contractor renewal',
        'rehiring' => 'Rehiring',
        'local_worker' => 'CLAB (local worker)',
        'green_card' => 'Green card',
        'clab_fee' => 'CLAB fee',
        'jim' => 'JIM',
        'fomema' => 'FOMEMA',
        'insurance' => 'Insurance',
        'transit_centre' => 'Transit centre',
        'others_sst' => 'Others (SST)',
        'others' => 'Others (no SST)',
    ];

    /** On a payment advice, the fees CLAB collects for others. Any other fee is CLAB's own. */
    private const COLLECTED_FOR = ['jim' => 'Immigration (JIM)', 'fomema' => 'FOMEMA', 'insurance' => 'Insurance', 'others' => 'Others'];

    /** @var array<string, array{payee: string, label: string, printed?: string, advised?: string, sst?: bool, rate?: float, country?: string, premium?: bool, describe?: bool, old?: bool}> */
    private const FEES = [
        // In the order Finance gave for VDR (28 Dec 2026). A VDR Outsource's admin fee was the special quota's before.
        'clab_admin' => ['payee' => 'clab', 'label' => 'Admin fees', 'sst' => true, 'rate' => 300],
        'quota_admin' => ['payee' => 'clab', 'label' => 'Admin fees (VDR Outsource)', 'printed' => 'Admin fees', 'advised' => 'Admin fees', 'sst' => true, 'rate' => 200],
        'transportation' => ['payee' => 'clab', 'label' => 'Transportation & documentation fees', 'sst' => true, 'rate' => 200],
        'clab_transit_centre' => ['payee' => 'clab', 'label' => 'Transit centre', 'sst' => true, 'rate' => 300],
        'fomema_processing' => ['payee' => 'clab', 'label' => 'FOMEMA processing fees', 'sst' => true, 'rate' => 20],
        'clab_green_card' => ['payee' => 'clab', 'label' => 'Green card', 'sst' => true, 'rate' => 115],

        'renewal_admin' => ['payee' => 'renewal_permit', 'label' => 'Admin fee', 'printed' => 'Admin fee ext', 'advised' => 'Admin fee (renewal)', 'sst' => true, 'rate' => 300],
        'renewal_admin_year_11' => ['payee' => 'renewal_permit', 'label' => 'Admin fee (year 11 and above)', 'printed' => 'Admin fee year 11 & above', 'advised' => 'Admin fee (renewal, year 11 and above)', 'sst' => true, 'rate' => 500],
        'renewal_green_card' => ['payee' => 'renewal_permit', 'label' => 'Green card', 'sst' => true, 'rate' => 60],

        'rehiring_1' => ['payee' => 'rehiring', 'label' => '1st payment', 'advised' => 'Rehiring, 1st payment', 'sst' => true],
        'rehiring_2' => ['payee' => 'rehiring', 'label' => '2nd payment', 'advised' => 'Rehiring, 2nd payment', 'sst' => true],

        'local_disbursement' => ['payee' => 'local_worker', 'label' => 'Disbursement', 'advised' => 'Disbursement (local worker)', 'sst' => true, 'old' => true],
        'local_reimbursement' => ['payee' => 'local_worker', 'label' => 'Reimbursement', 'advised' => 'Reimbursement (local worker)', 'sst' => true, 'old' => true],

        'green_card_new' => ['payee' => 'green_card', 'label' => 'New', 'advised' => 'Green card (new)', 'sst' => true],
        'green_card_renew' => ['payee' => 'green_card', 'label' => 'Renew', 'advised' => 'Green card (renewal)', 'sst' => true],

        'membership' => ['payee' => 'clab_fee', 'label' => 'Membership', 'sst' => true, 'old' => true],
        'introducer' => ['payee' => 'clab_fee', 'label' => 'Introducer', 'sst' => true, 'old' => true],

        'jim_plks' => ['payee' => 'jim', 'label' => 'PLKS', 'rate' => 60],
        'jim_fees' => ['payee' => 'jim', 'label' => 'Fees', 'advised' => 'Processing fee', 'rate' => 125],
        'jim_visa' => ['payee' => 'jim', 'label' => 'Visa', 'country' => 'visa_fee'],
        'jim_levy' => ['payee' => 'jim', 'label' => 'Levy (normal)', 'rate' => 1850],
        'jim_levy_year_11' => ['payee' => 'jim', 'label' => 'Levy (year 11 and above)', 'rate' => 6000],
        'jim_levy_3_months' => ['payee' => 'jim', 'label' => 'Levy (3 months, G1-G3)'],
        'jim_levy_6_months' => ['payee' => 'jim', 'label' => 'Levy (6 months, G1-G3)'],
        'jim_special_pass' => ['payee' => 'jim', 'label' => 'Special Pass (SP)', 'printed' => 'SP', 'rate' => 20],
        'jim_cancel_permit' => ['payee' => 'jim', 'label' => 'Cancel Permit (CP)', 'printed' => 'CP', 'country' => 'cancel_permit_fee'],
        'jim_compound' => ['payee' => 'jim', 'label' => 'Compound', 'rate' => 1000],

        // FOMEMA's price has SST in it already: CLAB passes it on and charges none itself. Set in Renewal > FOMEMA Fees.
        'fomema_medical' => ['payee' => 'fomema', 'label' => 'Medical'],
        'fomema_online' => ['payee' => 'fomema', 'label' => 'Online fees'],

        'insurance_ig' => ['payee' => 'insurance', 'label' => 'Insurance Guarantee (IG)', 'printed' => 'IG', 'sst' => true, 'premium' => true],
        'insurance_fwhs' => ['payee' => 'insurance', 'label' => 'Hospital insurance (FWHS)', 'printed' => 'FWHS', 'sst' => true, 'premium' => true],
        'insurance_fwcs' => ['payee' => 'insurance', 'label' => 'Workmen compensation (FWCS)', 'printed' => 'FWCS', 'sst' => true],

        'transit_fees' => ['payee' => 'transit_centre', 'label' => 'Fees', 'advised' => 'Transit centre', 'sst' => true, 'old' => true],
        'transit_green_card' => ['payee' => 'transit_centre', 'label' => 'Green card', 'sst' => true, 'old' => true],

        // What legacy's remarks say its "Others" amounts were for
        'special_pass_processing' => ['payee' => 'others_sst', 'label' => 'SP processing fee', 'advised' => 'Special Pass processing fee', 'sst' => true, 'rate' => 500],
        'quota_documentation' => ['payee' => 'others_sst', 'label' => 'Documentation fee (special quota)', 'sst' => true, 'rate' => 200, 'old' => true],
        'sicw_admin' => ['payee' => 'others_sst', 'label' => 'SICW admin fee', 'sst' => true, 'rate' => 50],
        'sicw_renewal_admin' => ['payee' => 'others_sst', 'label' => 'SICW renewal admin fee', 'sst' => true, 'rate' => 25],
        'green_card_processing' => ['payee' => 'others_sst', 'label' => 'Green card processing fee', 'sst' => true, 'rate' => 20],
        'other_fees' => ['payee' => 'others_sst', 'label' => 'Amount (with SST)', 'printed' => 'Other fees', 'advised' => 'Other fees', 'sst' => true, 'describe' => true],

        'salary_deposit' => ['payee' => 'others', 'label' => 'Salary deposit', 'rate' => 1700],
        'sicw_class' => ['payee' => 'others', 'label' => 'SICW class', 'rate' => 40],
        'sicw_green_card' => ['payee' => 'others', 'label' => 'SICW green card', 'rate' => 35],
        'green_card_replacement' => ['payee' => 'others', 'label' => 'Green card replacement', 'rate' => 60],
        'transfer_endorsement' => ['payee' => 'others', 'label' => 'Transfer endorsement', 'rate' => 200],
        'fomema_appeal' => ['payee' => 'others', 'label' => 'FOMEMA appeal'],
        'guarantee_deposit' => ['payee' => 'others', 'label' => 'Guarantee deposit'],
        'excess_payment' => ['payee' => 'others', 'label' => 'Excess payment'],
        'other_charges' => ['payee' => 'others', 'label' => 'Amount (without SST)', 'printed' => 'Other charges', 'advised' => 'Other charges', 'describe' => true],
    ];

    /** The fees of a renewal that are others from year 11 on. */
    public const FROM_YEAR_11 = ['renewal_admin' => 'renewal_admin_year_11', 'jim_levy' => 'jim_levy_year_11'];

    /** Rates that aren't one fee's: each with its label and starting value (Configuration > Finance > Receipt Fees). */
    public const OTHER_RATES = [
        'sst_percent' => ['label' => 'SST (%)', 'value' => 8, 'note' => 'On the fees CLAB charges SST on.'],
        'ig_percent' => ['label' => 'IG premium (% of the security deposit)', 'value' => 1.5, 'note' => 'Each nationality\'s deposit is in Fees by Country.'],
        'ig_minimum' => ['label' => 'IG minimum premium (RM)', 'value' => 50, 'note' => 'For the whole receipt, however few workers.'],
        'fwhs_premium' => ['label' => 'FWHS premium, a worker (RM)', 'value' => 120, 'note' => 'Hospital insurance.'],
        'stamp_duty' => ['label' => 'Stamp duty, a policy (RM)', 'value' => 10, 'note' => 'Added to IG and to FWHS, with no SST on it.'],
    ];

    /** The settings that hold the rates: receipt_fee.jim_levy. */
    private const SETTING = 'receipt_fee.';

    /**
     * @param  array<string, float>  $rates  each rate by fee, and OTHER_RATES
     * @param  array<string, array<string, ?float>>  $countries  each nationality's fees, by list_options column
     */
    private function __construct(private array $rates, private array $countries, private float $checkup) {}

    /** The rates as Super Admin have them now. */
    public static function current(): self
    {
        $saved = Setting::where('name', 'like', self::SETTING.'%')->get()
            ->mapWithKeys(fn (Setting $setting): array => [substr($setting->name, strlen(self::SETTING)) => (float) $setting->value])->all();

        return new self(
            array_intersect_key($saved, self::startingRates()) + self::startingRates(),
            ListOption::inList('nationalities')->get()
                ->mapWithKeys(fn (ListOption $option): array => [$option->value => array_map(
                    fn ($fee): ?float => $fee === null ? null : (float) $fee,
                    $option->only(['visa_fee', 'cancel_permit_fee', 'security_deposit']),
                )])->all(),
            (float) Setting::valueOf(Setting::FOMEMA_CHECKUP_FEE),
        );
    }

    /**
     * Every fee, by key, in the order of PAYEES. A contractor's membership has one a term, at CLAB's price
     * (Contractor::MEMBERSHIP_TERMS).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        static $all = null;
        if ($all !== null) {
            return $all;
        }

        $terms = fn (string $payee, string $label): array => collect(Contractor::MEMBERSHIP_TERMS)
            ->mapWithKeys(fn (int $price, int $years): array => ["{$payee}_{$years}" => [
                'payee' => $payee, 'label' => "{$label} {$years} ".str('year')->plural($years), 'fixed' => $price,
                'advised' => 'Contractor '.lcfirst($label)." ({$years} ".str('year')->plural($years).')',
            ]])->all();

        return $all = collect(self::FEES + $terms('contractor_registration', 'Registration') + $terms('contractor_renewal', 'Renewal'))
            ->sortBy(fn (array $fee): int => array_search($fee['payee'], array_keys(self::PAYEES), true))
            ->all();
    }

    /** @return ?array<string, mixed> */
    public static function find(string $fee): ?array
    {
        return self::all()[$fee] ?? null;
    }

    /** Whether it is still charged, so that a receipt or payment advice can take it. */
    public static function isCharged(string $fee): bool
    {
        return ! (self::find($fee)['old'] ?? false);
    }

    /** "Levy (normal)". */
    public static function label(string $fee): string
    {
        return self::find($fee)['label'] ?? $fee;
    }

    /** As on the printed receipt: "LEVY (NORMAL)", "IG". */
    public static function printedLabel(string $fee): string
    {
        return mb_strtoupper(self::find($fee)['printed'] ?? self::label($fee));
    }

    /** As on the printed payment advice: "Admin fee (renewal)", "Insurance Guarantee (IG)". */
    public static function advisedLabel(string $fee): string
    {
        return self::find($fee)['advised'] ?? self::label($fee);
    }

    /**
     * Whose fee it is, on the printed payment advice: "CLAB", "Immigration (JIM)". Not "paid to", as the contractor pays
     * all of it to CLAB.
     */
    public static function collectedFor(string $fee): string
    {
        return self::COLLECTED_FOR[self::find($fee)['payee'] ?? 'others'] ?? 'CLAB';
    }

    /**
     * Whether a fee's SST is CLAB's own service tax, which CLAB charges and accounts for. An insurance policy's is the
     * insurer's: CLAB passes it on with the premium, so on the printed receipt it is in the amount, at 0%.
     */
    public static function sstIsClabs(string $fee): bool
    {
        return (self::find($fee)['payee'] ?? null) !== 'insurance';
    }

    /** "JIM: Levy (normal)": where the payee isn't beside it. */
    public static function fullLabel(string $fee): string
    {
        $found = self::find($fee);

        return $found ? self::PAYEES[$found['payee']].': '.$found['label'] : $fee;
    }

    /** Whom a fee is paid to: "JIM". */
    public static function payeeLabel(string $fee): string
    {
        return self::PAYEES[self::find($fee)['payee'] ?? 'others'];
    }

    /** @return array<string, float> the rates SKIM starts with, by fee, and OTHER_RATES */
    public static function startingRates(): array
    {
        return array_map(fn (array $fee): float => (float) $fee['rate'], array_filter(self::FEES, fn (array $fee): bool => isset($fee['rate'])))
            + array_map(fn (array $rate): float => (float) $rate['value'], self::OTHER_RATES);
    }

    /**
     * Keeps the rates that are new ones.
     *
     * @param  array<string, float>  $rates  by fee with a rate, or OTHER_RATES key
     */
    public static function setRates(array $rates): void
    {
        $current = self::current();

        foreach (array_intersect_key($rates, self::startingRates()) as $key => $value) {
            if ($current->rate($key) !== round($value, 2)) {
                Setting::put(self::SETTING.$key, round($value, 2));
            }
        }
    }

    public function rate(string $key): float
    {
        return $this->rates[$key];
    }

    /** The same rates, with SST at the rate a receipt was issued at: to correct it. */
    public function withSst(float $percent): self
    {
        return new self(['sst_percent' => $percent] + $this->rates, $this->countries, $this->checkup);
    }

    /**
     * What a fee comes to for this many workers from this country, before SST, and its SST, in RM ("5550.00"); or null
     * when SKIM can't tell: it has no set amount, or the workers or their country aren't known yet.
     *
     * @return ?array{amount: string, sst: string}
     */
    public function suggest(string $fee, ?int $workers, ?string $country): ?array
    {
        $found = self::find($fee);
        $perWorker = fn (?float $rate): ?int => $rate === null || ! $workers ? null : self::sen($rate) * $workers;

        $amount = match (true) {
            $found === null => null,
            isset($found['fixed']) => self::sen($found['fixed']),
            isset($found['rate']) => $perWorker($this->rate($fee)),
            isset($found['country']) => $perWorker($this->countries[$country][$found['country']] ?? null),
            $fee === 'fomema_medical' => $perWorker($this->checkup),
            isset($found['premium']) => $this->premium($fee, $workers, $country),
            default => null,
        };

        return $amount === null ? null : ['amount' => self::rm($amount), 'sst' => $this->sstOn($fee, self::rm($amount))];
    }

    /** The SST on this much of a fee, in RM: none on one without SST, nor on an insurance policy's stamp duty. */
    public function sstOn(string $fee, string|float $amount): string
    {
        $found = self::find($fee);
        $taxed = self::sen($amount) - (isset($found['premium']) ? self::sen($this->rate('stamp_duty')) : 0);

        return self::rm(($found['sst'] ?? false) && $taxed > 0 ? (int) round($taxed * $this->rate('sst_percent') / 100) : 0);
    }

    /** An insurance policy for them all, with its stamp duty, in sen: IG by the security deposit it stands in for, FWHS so much a worker. */
    private function premium(string $fee, ?int $workers, ?string $country): ?int
    {
        $deposit = $this->countries[$country]['security_deposit'] ?? null;

        $premium = match (true) {
            ! $workers => null,
            $fee === 'insurance_fwhs' => self::sen($this->rate('fwhs_premium')) * $workers,
            $deposit === null => null,
            default => max(self::sen($this->rate('ig_minimum')), (int) round(self::sen($deposit) * $workers * $this->rate('ig_percent') / 100)),
        };

        return $premium === null ? null : $premium + self::sen($this->rate('stamp_duty'));
    }

    /** RM as whole sen: money is added up in sen, so no cent is lost to rounding. */
    public static function sen(string|float|int|null $rm): int
    {
        return is_numeric($rm) ? (int) round((float) $rm * 100) : 0;
    }

    /** Sen as RM, for an input or a decimal column: "6163.50". */
    public static function rm(int $sen): string
    {
        return number_format($sen / 100, 2, '.', '');
    }
}
