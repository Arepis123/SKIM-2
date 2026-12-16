<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One setting Super Admin keep in Configuration, by name, such as whether the sign-in form has its flowing backdrop.
 * A setting not saved yet has its default (DEFAULTS).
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

    /** @var array<string, mixed> */
    public const DEFAULTS = [
        self::SIGN_IN_BACKDROP => true,
        self::TWO_STEP_SIGN_IN => false,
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
