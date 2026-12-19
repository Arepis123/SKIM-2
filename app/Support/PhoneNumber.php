<?php

namespace App\Support;

/**
 * Phone numbers are kept in the international (E.164) form that flux:phone gives for a complete number, e.g.
 * +60161673822, and shown as kept. Numbers from before (a contractor's phone typed in, legacy data) are written
 * all sorts of ways: international() turns them into that form where it can tell the number for sure.
 */
class PhoneNumber
{
    /** A complete number: + and the calling code, then the number, 8 to 15 digits in all. */
    public const INTERNATIONAL = '/^\+[1-9]\d{7,14}$/';

    /** Malaysia's calling code. */
    public const MALAYSIA = '60';

    /** What to say when a number isn't one complete number. */
    public const MESSAGE = 'Enter one full phone number, e.g. 012-345 6789.';

    /** The same, for a next of kin's number, which may be from home or here. */
    public const MESSAGE_WITH_COUNTRY = 'Enter one full phone number, with its country picked.';

    /**
     * A Malaysian mobile written the local way: 01x and 7 more digits, or 011/015 and 8; the 0 may be left off, as
     * legacy often did.
     */
    public const MALAYSIAN_MOBILE = '/^0?1[02346789]\d{7}$|^0?1[15]\d{8}$/';

    /**
     * Each nationality on the list (Configuration > Nationalities): its country (ISO 3166 code, for flux:phone) and
     * calling code.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const NATIONALITY_COUNTRIES = [
        'Bangladesh' => ['BD', '880'], 'Cambodia' => ['KH', '855'], 'China' => ['CN', '86'], 'India' => ['IN', '91'],
        'Indonesia' => ['ID', '62'], 'Laos' => ['LA', '856'], 'Myanmar' => ['MM', '95'], 'Nepal' => ['NP', '977'],
        'Pakistan' => ['PK', '92'], 'Philippines' => ['PH', '63'], 'Sri Lanka' => ['LK', '94'], 'Thailand' => ['TH', '66'],
        'Vietnam' => ['VN', '84'],
    ];

    /**
     * $number in the international form, or as given (trimmed) when it can't be told for sure: then INTERNATIONAL
     * refuses it, and staff put it right. Two numbers in one, or a "-", stay as given.
     *
     * A number with its calling code keeps it: +65 9123 4567, 0065…, and digits that start with one (6012…, and 11
     * digits or more without a leading 0, such as legacy next of kin's 880…). A number written the local way takes
     * $callingCode: 012-345 6789, or legacy's 123456789 with the 0 left off. With $callingCode null such a number
     * can't be told, and stays as given.
     */
    public static function international(?string $number, ?string $callingCode = self::MALAYSIA): string
    {
        $number = trim((string) $number);
        $digits = (string) preg_replace('/\D/', '', $number);

        $international = match (true) {
            str_starts_with($number, '+') => '+'.$digits,
            str_starts_with($digits, '00') => '+'.substr($digits, 2),
            str_starts_with($digits, '0') => $callingCode === null ? '' : '+'.$callingCode.substr($digits, 1),
            str_starts_with($digits, self::MALAYSIA) && strlen($digits) >= 10, strlen($digits) >= 11 => '+'.$digits,
            strlen($digits) >= 8 => $callingCode === null ? '' : '+'.$callingCode.$digits,
            default => '',
        };

        return preg_match(self::INTERNATIONAL, $international) ? $international : $number;
    }

    /**
     * A next of kin's number, of a worker of $nationality, in the international form. Written the local way, it is
     * taken as from the worker's home country, unless it is shaped like a Malaysian mobile (MALAYSIAN_MOBILE): most of
     * legacy's are, and no home country's mobiles start 01x but Bangladesh's, which have 11 digits. Of a nationality
     * not on the list, it can't be told, and stays as given.
     */
    public static function nextOfKin(?string $number, ?string $nationality): string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $number);

        return self::international($number, preg_match(self::MALAYSIAN_MOBILE, $digits) ? self::MALAYSIA : self::callingCodeFor($nationality));
    }

    /**
     * The countries flux:phone offers: Malaysia, then the workers' home countries (NATIONALITY_COUNTRIES). A nationality
     * added in Configuration needs adding there too, before its country is offered.
     *
     * @return list<string>
     */
    public static function countries(): array
    {
        return ['MY', ...array_column(self::NATIONALITY_COUNTRIES, 0)];
    }

    /** The country flux:phone starts on for someone of $nationality: their home country, else Malaysia. */
    public static function countryFor(?string $nationality): string
    {
        return self::NATIONALITY_COUNTRIES[$nationality][0] ?? 'MY';
    }

    /** The calling code of $nationality's home country, or null for a nationality not on the list. */
    public static function callingCodeFor(?string $nationality): ?string
    {
        return self::NATIONALITY_COUNTRIES[$nationality][1] ?? null;
    }
}
