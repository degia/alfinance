<?php

namespace App\Enums;

/**
 * Warna kartu akun. Kode warnanya ada di `resources/js/lib/cards.ts`.
 */
enum CardColor: string
{
    case Graphite = 'graphite';
    case Gold = 'gold';
    case Blue = 'blue';
    case Green = 'green';
    case Purple = 'purple';
    case Red = 'red';
    case Copper = 'copper';
    case Teal = 'teal';
}
