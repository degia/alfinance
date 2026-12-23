<?php

namespace App\Enums;

/**
 * Cara sebuah utang/piutang dicicil.
 *
 * `Flexible` = bebas tenor: dibayar kapan saja, berapa saja, tanpa tagihan
 * otomatis.
 * `Tenor` = jumlah cicilan dan tanggal iuran tetap; tagihannya dibuat otomatis
 * setiap bulan dan menunggu konfirmasi.
 */
enum DebtMethod: string
{
    case Flexible = 'flexible';
    case Tenor = 'tenor';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::Flexible => 'Metode Bebas Tenor',
            self::Tenor => 'Metode Tenor',
        };
    }
}
