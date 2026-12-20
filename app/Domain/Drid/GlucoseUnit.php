<?php

declare(strict_types=1);

namespace App\Domain\Drid;

final class GlucoseUnit
{
    public const MMOL_FACTOR = 18.0;
    public const MIN_PLAUSIBLE_MGDL = 20.0;
    public const MAX_PLAUSIBLE_MGDL = 600.0;

    public static function detect(float $v): string
    {
        if ($v < 20.0) {
            return 'mmol';
        }
        if ($v < 40.0) {
            return 'ambiguous';
        }

        return 'mgdl';
    }

    public static function toMgdl(float $v, string $unit): float
    {
        return $unit === 'mmol' ? $v * self::MMOL_FACTOR : $v;
    }

    public static function plausible(float $mgdl): bool
    {
        return $mgdl >= self::MIN_PLAUSIBLE_MGDL && $mgdl <= self::MAX_PLAUSIBLE_MGDL;
    }
}
