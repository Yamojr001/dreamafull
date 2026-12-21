<?php

declare(strict_types=1);

namespace App\Domain\Drid;

final class GlucoseUnit
{
    public const MIN_PLAUSIBLE_MGDL = 20;
    public const MAX_PLAUSIBLE_MGDL = 600;

    public static function detect(int|float $v): string
    {
        if ($v < 20) {
            return 'mmol';
        }
        if ($v < 40) {
            return 'ambiguous';
        }

        return 'mgdl';
    }

    /**
     * Convert to whole mg/dL, rounding half up AFTER conversion (matches drid_reference.py).
     */
    public static function toMgdl(int|float|string $value, string $unit): int
    {
        if ($unit === 'mmol') {
            $hundredths = DecimalMath::roundHalfUpScaled($value, 2);

            return intdiv($hundredths * 18 + 50, 100);
        }

        return DecimalMath::roundHalfUpScaled($value, 0);
    }

    public static function plausible(int $mgdl): bool
    {
        return $mgdl >= self::MIN_PLAUSIBLE_MGDL && $mgdl <= self::MAX_PLAUSIBLE_MGDL;
    }
}
