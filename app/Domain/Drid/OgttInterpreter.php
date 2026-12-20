<?php

declare(strict_types=1);

namespace App\Domain\Drid;

final readonly class OgttEvaluation
{
    public function __construct(
        public OgttCategory $fasting,
        public ?OgttCategory $twoHour,
        public ?OgttCategory $overall,
        public bool $late,
        public bool $indicativeOnly,
        public ?string $baselineStopAlert,
    ) {}
}

final class OgttInterpreter
{
    public function __construct(
        private float $fastingPrediabetes = 100.0,
        private float $fastingDiabetes = 126.0,
        private float $twoHourPrediabetes = 140.0,
        private float $twoHourDiabetes = 200.0,
        private int $lateThresholdMinutes = 10,
        private float $baselineStopLow = 70.0,
        private float $baselineStopHigh = 250.0,
    ) {}

    /** @param array<string, mixed> $ogtt */
    public static function fromRulesArray(array $ogtt): self
    {
        return new self(
            fastingPrediabetes: (float) $ogtt['fasting'][0],
            fastingDiabetes: (float) $ogtt['fasting'][1],
            twoHourPrediabetes: (float) $ogtt['two_hour'][0],
            twoHourDiabetes: (float) $ogtt['two_hour'][1],
            lateThresholdMinutes: (int) $ogtt['late_minutes'],
            baselineStopLow: (float) ($ogtt['baseline_stop_low_mgdl'] ?? 70.0),
            baselineStopHigh: (float) ($ogtt['baseline_stop_high_mgdl'] ?? 250.0),
        );
    }

    public function baselineStopAlert(float $fastingMgdl): ?string
    {
        if ($fastingMgdl < $this->baselineStopLow) {
            return 'hypoglycemia';
        }
        if ($fastingMgdl > $this->baselineStopHigh) {
            return 'severe_hyperglycemia';
        }

        return null;
    }

    public function fasting(float $mgdl): OgttCategory
    {
        return match (true) {
            $mgdl >= $this->fastingDiabetes => OgttCategory::Diabetes,
            $mgdl >= $this->fastingPrediabetes => OgttCategory::Prediabetes,
            default => OgttCategory::Normal,
        };
    }

    public function twoHour(float $mgdl): OgttCategory
    {
        return match (true) {
            $mgdl >= $this->twoHourDiabetes => OgttCategory::Diabetes,
            $mgdl >= $this->twoHourPrediabetes => OgttCategory::Prediabetes,
            default => OgttCategory::Normal,
        };
    }

    public function overall(float $fasting, float $twoHour): OgttCategory
    {
        $a = $this->fasting($fasting);
        $b = $this->twoHour($twoHour);

        return $a->value >= $b->value ? $a : $b;
    }

    public function isLate(int $elapsedMinutes): bool
    {
        return $elapsedMinutes > (120 + $this->lateThresholdMinutes);
    }

    public function evaluate(
        float $fastingMgdl,
        ?float $twoHourMgdl = null,
        ?int $elapsedMinutes = null,
        ?string $baselineSource = null,
        ?string $secondSource = null,
    ): OgttEvaluation {
        $fCat = $this->fasting($fastingMgdl);
        $stop = $this->baselineStopAlert($fastingMgdl);
        $indicative = $baselineSource === 'meter' || $secondSource === 'meter';

        if ($stop !== null || $twoHourMgdl === null) {
            return new OgttEvaluation(
                fasting: $fCat,
                twoHour: null,
                overall: null,
                late: false,
                indicativeOnly: $indicative,
                baselineStopAlert: $stop,
            );
        }

        $tCat = $this->twoHour($twoHourMgdl);
        $oCat = $fCat->value >= $tCat->value ? $fCat : $tCat;

        return new OgttEvaluation(
            fasting: $fCat,
            twoHour: $tCat,
            overall: $oCat,
            late: $elapsedMinutes !== null ? $this->isLate($elapsedMinutes) : false,
            indicativeOnly: $indicative,
            baselineStopAlert: null,
        );
    }
}
