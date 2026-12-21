<?php

declare(strict_types=1);

namespace App\Domain\Drid;

/**
 * Decimal-safe, pure-integer arithmetic helpers matching drid_reference.py.
 * Zero binary floating-point rounding drift across PHP, Dart, and Python.
 */
final class DecimalMath
{
    /**
     * Multiply a decimal number by 10^scaleDigits and round half up to an integer.
     * Matches Python: int(Decimal(str(v)) * (10**scaleDigits)).quantize(Decimal(1), ROUND_HALF_UP)
     */
    public static function roundHalfUpScaled(int|float|string $value, int $scaleDigits = 0): int
    {
        if (is_int($value)) {
            return $value * (10 ** $scaleDigits);
        }

        $str = is_string($value) ? trim($value) : self::floatToExactDecimalString($value);
        $negative = false;
        if (str_starts_with($str, '-')) {
            $negative = true;
            $str = substr($str, 1);
        } elseif (str_starts_with($str, '+')) {
            $str = substr($str, 1);
        }

        // Expand scientific notation if present
        if (stripos($str, 'e') !== false) {
            $str = rtrim(rtrim(sprintf('%.12F', (float) $str), '0'), '.');
        }

        $parts = explode('.', $str, 2);
        $intPart = ltrim($parts[0], '0');
        if ($intPart === '') {
            $intPart = '0';
        }
        $fracPart = $parts[1] ?? '';

        $paddedFrac = str_pad($fracPart, $scaleDigits + 1, '0', STR_PAD_RIGHT);
        $shifted = $intPart . substr($paddedFrac, 0, $scaleDigits);
        $nextDigit = (int) $paddedFrac[$scaleDigits];

        $result = (int) $shifted;
        if ($nextDigit >= 5) {
            $result++;
        }

        return $negative ? -$result : $result;
    }

    public static function bmiTenths(int|float|string $weightKg, int $heightCm): int
    {
        $wt10 = self::roundHalfUpScaled($weightKg, 1);
        $h2 = $heightCm * $heightCm;

        return intdiv(2 * $wt10 * 10000 + $h2, 2 * $h2);
    }

    public static function hba1cTenths(int|float|string $pct): int
    {
        return self::roundHalfUpScaled($pct, 1);
    }

    public static function weightedScore(int $weightedTenthsSum, int $totalWeight): int
    {
        return intdiv(20 * $weightedTenthsSum + $totalWeight, 2 * $totalWeight);
    }

    private static function floatToExactDecimalString(float $v): string
    {
        // PHP 8 json_encode uses serialize_precision=-1 (shortest exact decimal representation)
        $encoded = json_encode($v);
        if (is_string($encoded) && $encoded !== 'false' && stripos($encoded, 'e') === false) {
            return $encoded;
        }

        return rtrim(rtrim(sprintf('%.12F', $v), '0'), '.');
    }
}
