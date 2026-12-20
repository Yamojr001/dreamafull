<?php

declare(strict_types=1);

namespace App\Domain\Drid;

enum OgttCategory: int
{
    case Normal = 0;
    case Prediabetes = 1;
    case Diabetes = 2;

    public function wireValue(): string
    {
        return match ($this) {
            self::Normal => 'normal',
            self::Prediabetes => 'prediabetes',
            self::Diabetes => 'diabetes',
        };
    }
}
