<?php

namespace Tests\Unit;

use App\Support\AmountInWords;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AmountInWordsTest extends TestCase
{
    #[DataProvider('amounts')]
    public function test_an_amount_is_worded_as_legacy_prints_it(string $rm, string $words): void
    {
        $this->assertSame($words, AmountInWords::of($rm));
    }

    /** @return array<string, array{string, string}> */
    public static function amounts(): array
    {
        return [
            'nothing' => ['0.00', 'zero'],
            'sen only' => ['0.05', 'zero point zero five'],
            'under twenty' => ['19.00', 'nineteen'],
            'whole tens' => ['40.00', 'forty'],
            'whole hundreds' => ['300.00', 'three hundred'],
            'thousands and a few' => ['1005.25', 'one thousand and five point two five'],
            "legacy's own receipt" => ['7792.70', 'seven thousand, seven hundred and ninety-two point seven'],
            'hundreds of thousands' => ['215040.00', 'two hundred and fifteen thousand and forty'],
            'millions' => ['1200300.10', 'one million, two hundred thousand, three hundred point one'],
        ];
    }

    #[DataProvider('ringgitAndCents')]
    public function test_an_advice_words_ringgit_and_sen_apart(string $rm, string $words): void
    {
        $this->assertSame($words, AmountInWords::ringgitAndCents($rm));
    }

    /** @return array<string, array{string, string}> */
    public static function ringgitAndCents(): array
    {
        return [
            'no sen' => ['5000.00', 'Ringgit Malaysia five thousand only'],
            'tens of cents' => ['5220.80', 'Ringgit Malaysia five thousand, two hundred and twenty and cents eighty only'],
            'under ten cents' => ['12.05', 'Ringgit Malaysia twelve and cents five only'],
            'one cent' => ['12.01', 'Ringgit Malaysia twelve and cent one only'],
        ];
    }
}
