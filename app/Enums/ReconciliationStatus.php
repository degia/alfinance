<?php

namespace App\Enums;

/**
 * Status sesi rekonsiliasi.
 *
 * `InProgress` adalah lembar kerja: transaksi boleh dicentang dan dilepas,
 * dan belum ada yang terkunci. `Completed` berarti saldo akun sudah
 * dinyatakan cocok dengan rekening koran — transaksi di dalamnya ikut
 * terkunci sampai sesinya dibuka kembali.
 */
enum ReconciliationStatus: string
{
    case InProgress = 'in_progress';
    case Completed = 'completed';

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
            self::InProgress => 'Berjalan',
            self::Completed => 'Selesai',
        };
    }

    /**
     * Sesi ini masih boleh diubah isinya (centang/lepas transaksi)?
     */
    public function isEditable(): bool
    {
        return $this === self::InProgress;
    }
}
