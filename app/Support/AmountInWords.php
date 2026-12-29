<?php

namespace App\Support;

/**
 * An amount in RM in words, as legacy prints it on an official receipt: 7,792.70 is "seven thousand, seven hundred and
 * ninety-two point seven". Written here, as PHP's own (intl) words it otherwise and may not be on the server.
 */
class AmountInWords
{
    private const ONES = [
        'zero', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine', 'ten', 'eleven', 'twelve', 'thirteen',
        'fourteen', 'fifteen', 'sixteen', 'seventeen', 'eighteen', 'nineteen',
    ];

    private const TENS = [2 => 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

    /** @param  string  $rm  as a decimal column has it: "7792.70" */
    public static function of(string $rm): string
    {
        [$ringgit, $sen] = explode('.', $rm) + [1 => ''];
        $sen = rtrim($sen, '0');

        return self::whole((int) $ringgit)
            .($sen === '' ? '' : ' point '.implode(' ', array_map(fn (string $digit): string => self::ONES[(int) $digit], str_split($sen))));
    }

    /**
     * As on a cheque, for the payment advice: "Ringgit Malaysia five thousand, two hundred and twenty and cents eighty only".
     *
     * @param  string  $rm  as a decimal column has it: "5220.80"
     */
    public static function ringgitAndCents(string $rm): string
    {
        [$ringgit, $sen] = explode('.', $rm) + [1 => '0'];

        return 'Ringgit Malaysia '.self::whole((int) $ringgit).((int) $sen ? ' and '.((int) $sen === 1 ? 'cent' : 'cents').' '.self::whole((int) $sen) : '').' only';
    }

    private static function whole(int $number): string
    {
        if ($number < 20) {
            return self::ONES[$number];
        }
        if ($number < 100) {
            return self::TENS[intdiv($number, 10)].($number % 10 ? '-'.self::ONES[$number % 10] : '');
        }

        [$unit, $word] = match (true) {
            $number < 1000 => [100, 'hundred'],
            $number < 1000000 => [1000, 'thousand'],
            default => [1000000, 'million'],
        };
        $rest = $number % $unit;

        return self::whole(intdiv($number, $unit)).' '.$word.match (true) {
            $rest === 0 => '',
            $rest < 100 => ' and '.self::whole($rest),
            default => ', '.self::whole($rest),
        };
    }
}
