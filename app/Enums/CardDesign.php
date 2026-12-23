<?php

namespace App\Enums;

/**
 * Motif kartu akun. Gambarnya ada di `resources/js/components/CardArtwork.vue`.
 */
enum CardDesign: string
{
    case Petal = 'petal';
    case Waves = 'waves';
    case Facets = 'facets';
    case Rings = 'rings';
    case Kawung = 'kawung';
    case Carbon = 'carbon';
    case Aurora = 'aurora';
    case Stripes = 'stripes';
}
