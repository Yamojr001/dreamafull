<?php

declare(strict_types=1);

namespace App\Domain\Drid;

final readonly class OgttEvaluation
{
    public function __construct(
        public ?string $stop, // 'low' | 'high' | null
        public ?OgttCategory $fasting,
        public ?OgttCategory $twoHour,
        public ?OgttCategory $overall,
        public bool $late,
        public bool $indicativeOnly,
    ) {}

    public function stopAlertType(): ?string
    {
        return match ($this->stop) {
            'low' => 'hypoglycemia',
            'high' => 'severe_hyperglycemia',
            default => null,
        };
    }
}

final class OgttInterpreter
{
    public function __construct(
        private int $fastingPrediabetes = 100,
        private int $fastingDiabetes = 126,
        private int $twoHourPrediabetes = 140,
        private int $twoHourDiabetes = 200,
        private int $lateAfterMinutes = 130,
        private int $baselineStopLow = 70,
        private int $baselineStopSevereLow = 54,
        private int $baselineStopHigh = 250,
    ) {}

    /** @param array<string, mixed> $ogtt */
    public static function fromRulesArray(array $ogtt, int $severeLowMgdl = 54): self
    {
        return new self(
            fastingPrediabetes: (int) $ogtt['fasting'][0],
            fastingDiabetes: (int) $ogtt['fasting'][1],
            twoHourPrediabetes: (int) $ogtt['two_hour'][0],
            twoHourDiabetes: (int) $ogtt['two_hour'][1],
            lateAfterMinutes: (int) ($ogtt['late_after_minutes'] ?? (120 + (int) ($ogtt['late_minutes'] ?? 10))),
            baselineStopLow: (int) ($ogtt['baseline_stop_low_mgdl'] ?? 70),
            baselineStopSevereLow: $severeLowMgdl,
            baselineStopHigh: (int) ($ogtt['baseline_stop_high_mgdl'] ?? 250),
        );
    }

    public function baselineStop(int $fastingMgdl): ?string
    {
        if ($fastingMgdl < $this->baselineStopLow) {
            return 'low';
        }
        if ($fastingMgdl > $this->baselineStopHigh) {
            return 'high';
        }

        return null;
    }

    public function baselineStopAlertType(int $fastingMgdl): ?string
    {
        if ($fastingMgdl < $this->baselineStopSevereLow) {
            return 'severe_hypoglycemia';
        }

        return match ($this->baselineStop($fastingMgdl)) {
            'low' => 'hypoglycemia',
            'high' => 'severe_hyperglycemia',
            default => null,
        };
    }

    public function fasting(int $mgdl): OgttCategory
    {
        return match (true) {
            $mgdl >= $this->fastingDiabetes => OgttCategory::Diabetes,
            $mgdl >= $this->fastingPrediabetes => OgttCategory::Prediabetes,
            default => OgttCategory::Normal,
        };
    }

    public function twoHour(int $mgdl): OgttCategory
    {
        return match (true) {
            $mgdl >= $this->twoHourDiabetes => OgttCategory::Diabetes,
            $mgdl >= $this->twoHourPrediabetes => OgttCategory::Prediabetes,
            default => OgttCategory::Normal,
        };
    }

    public function overall(int $fastingMgdl, int $twoHourMgdl): OgttCategory
    {
        $a = $this->fasting($fastingMgdl);
        $b = $this->twoHour($twoHourMgdl);

        return $a->value >= $b->value ? $a : $b;
    }

    public function isLate(int $minutesAfterDrink): bool
    {
        return $minutesAfterDrink > $this->lateAfterMinutes;
    }

    public function evaluateValues(
        int|float|string $baselineValue,
        string $baselineUnit,
        int|float|string|null $secondValue = null,
        ?string $secondUnit = null,
        ?int $minutesAfterDrink = null,
        ?string $baselineSource = null,
        ?string $secondSource = null,
    ): OgttEvaluation {
        $b = GlucoseUnit::toMgdl($baselineValue, $baselineUnit);
        $stop = $this->baselineStop($b);
        $indicative = $baselineSource === 'meter' || $secondSource === 'meter';

        if ($stop !== null) {
            return new OgttEvaluation(
                stop: $stop,
                fasting: null,
                twoHour: null,
                overall: null,
                late: false,
                indicativeOnly: $indicative,
            );
        }

        $fCat = $this->fasting($b);
        if ($secondValue === null || $secondUnit === null) {
            return new OgttEvaluation(
                stop: null,
                fasting: $fCat,
                twoHour: null,
                overall: null,
                late: false,
                indicativeOnly: $indicative,
            );
        }

        $t = GlucoseUnit::toMgdl($secondValue, $secondUnit);
        $hCat = $this->twoHour($t);
        $oCat = $fCat->value >= $hCat->value ? $fCat : $hCat;

        return new OgttEvaluation(
            stop: null,
            fasting: $fCat,
            twoHour: $hCat,
            overall: $oCat,
            late: $minutesAfterDrink !== null ? $this->isLate($minutesAfterDrink) : false,
            indicativeOnly: $indicative,
        );
    }
}
