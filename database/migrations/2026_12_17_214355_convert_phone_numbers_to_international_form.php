<?php

use App\Support\PhoneNumber;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phone numbers are kept in the international form flux:phone gives, e.g. +60161673822 (PhoneNumber). The numbers
 * already kept take it: written the local way (016-167 3822), as Malaysian; a next of kin's as from the worker's home
 * country, unless shaped like a Malaysian mobile (PhoneNumber::nextOfKin). One that can't be told for sure stays as it
 * is, for staff to put right when they next edit it: two numbers in one, or a "-".
 */
return new class extends Migration
{
    /** Each table's phone columns. */
    private const COLUMNS = [
        'contractors' => ['phone'],
        'directors' => ['phone'],
        'workers' => ['phone', 'next_of_kin_phone'],
        'permit_renewals' => ['sender_phone'],
        'vdr_batches' => ['sender_phone'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $select = ['id', ...$columns, ...($table === 'workers' ? ['nationality'] : [])];
            DB::table($table)->select($select)->orderBy('id')->chunkById(1000, function ($rows) use ($table, $columns) {
                foreach ($rows as $row) {
                    $changes = [];
                    foreach ($columns as $column) {
                        $number = $row->{$column};
                        $international = $column === 'next_of_kin_phone'
                            ? PhoneNumber::nextOfKin($number, $row->nationality)
                            : PhoneNumber::international($number);
                        if ($number !== null && $international !== $number && preg_match(PhoneNumber::INTERNATIONAL, $international)) {
                            $changes[$column] = $international;
                        }
                    }
                    if ($changes) {
                        DB::table($table)->where('id', $row->id)->update($changes);
                    }
                }
            });
        }
    }

    /** How each number was written before isn't kept: they stay international. */
    public function down(): void {}
};
