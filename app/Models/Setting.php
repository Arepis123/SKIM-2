<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One setting, by name: most are Super Admin's, kept in Configuration, such as whether the sign-in form has its flowing
 * backdrop, or FOMEMA's fees; a few are kept where the work is done, such as a payment request's last amount per worker, or the email
 * template staff change when notifying a contractor (Support\NotifyContractorEmail). A setting not saved yet has its
 * default (DEFAULTS).
 */
class Setting extends Model
{
    /** The flowing WebGL backdrop behind the sign-in form (resources/js/shader-art.js): on or off. */
    public const SIGN_IN_BACKDROP = 'sign_in.backdrop';

    /**
     * Two-step sign-in: a code emailed to staff signing in on a browser SKIM doesn't know yet (Auth\Login,
     * TrustedBrowser). Off until a Super Admin turns it on in Configuration, once SKIM's email is known to work.
     */
    public const TWO_STEP_SIGN_IN = 'sign_in.two_step';

    /** A FOMEMA checkup, in RM a worker, on a payment request (PaymentRequest): Configuration > Renewal > FOMEMA Fees. */
    public const FOMEMA_CHECKUP_FEE = 'fomema.checkup_fee';

    /** FOMEMA's convenience fee, in RM, once on each checkup payment request: Configuration > Renewal > FOMEMA Fees. */
    public const FOMEMA_CONVENIENCE_FEE = 'fomema.convenience_fee';

    /** A green card renewal, in RM a worker, paid to CIDB on a payment request (PaymentRequest): Configuration > Renewal > Green Card Fee. */
    public const GREEN_CARD_FEE = 'green_card.fee';

    /** A green card replaced outside a renewal, in RM a worker, paid to CIDB the same way: lost, or for a new passport (GreenCardReplacement::REASONS). */
    public const GREEN_CARD_LOST_FEE = 'green_card.lost_fee';

    public const GREEN_CARD_NEW_PASSPORT_FEE = 'green_card.new_passport_fee';

    /**
     * FOMEMA's fees as the user gave them, 23 Dec 2026, and the green card's: a renewal's, 29 Dec 2026, a new passport or not,
     * and a lost card's, 30 Dec 2026. A new passport outside a renewal is taken to cost as much as in one.
     *
     * @var array<string, mixed>
     */
    public const DEFAULTS = [
        self::SIGN_IN_BACKDROP => true,
        self::TWO_STEP_SIGN_IN => false,
        self::FOMEMA_CHECKUP_FEE => 223.56,
        self::FOMEMA_CONVENIENCE_FEE => 3.00,
        self::GREEN_CARD_FEE => 35.00,
        self::GREEN_CARD_LOST_FEE => 60.00,
        self::GREEN_CARD_NEW_PASSPORT_FEE => 35.00,
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'json'];
    }

    /** The setting's value, or its default while it has never been saved. */
    public static function valueOf(string $name): mixed
    {
        $setting = static::where('name', $name)->first();

        return $setting ? $setting->value : (self::DEFAULTS[$name] ?? null);
    }

    public static function put(string $name, mixed $value): void
    {
        static::updateOrCreate(['name' => $name], ['value' => $value]);
    }
}
