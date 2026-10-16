<?php

declare(strict_types=1);

namespace App\Enums;

/** Tamanhos aceitos em `per_page`; o DEFAULT vale quando o parâmetro não vem. */
enum PageSize: int
{
    public const DEFAULT = 15;

    case Ten = 10;
    case TwentyFive = 25;
    case Fifty = 50;
    case Hundred = 100;
}
