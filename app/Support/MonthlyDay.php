<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Tanggal tetap dalam bulan (mis. "setiap tanggal 31").
 *
 * Bulan yang lebih pendek memakai hari terakhirnya, dan karena tanggal selalu
 * dihitung dari angka aslinya, tanggal 31 kembali ke 31 setelah Februari.
 */
final class MonthlyDay
{
    public static function inMonth(CarbonImmutable $month, int $day): CarbonImmutable
    {
        $first = $month->startOfMonth();

        return $first->day(min($day, $first->daysInMonth));
    }

    /**
     * Tanggal `$day` pertama yang jatuh pada atau setelah `$floor`.
     */
    public static function onOrAfter(CarbonImmutable $floor, int $day): CarbonImmutable
    {
        $floor = $floor->startOfDay();
        $candidate = self::inMonth($floor, $day);

        return $candidate->lessThan($floor)
            ? self::inMonth($floor->startOfMonth()->addMonth(), $day)
            : $candidate;
    }

    /**
     * Tanggal `$day` sekian bulan setelah bulan `$from`.
     */
    public static function monthsAfter(CarbonImmutable $from, int $months, int $day): CarbonImmutable
    {
        return self::inMonth($from->startOfMonth()->addMonths($months), $day);
    }
}
