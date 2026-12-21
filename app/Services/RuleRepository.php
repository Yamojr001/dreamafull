<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\Drid\RuleSet;
use App\Models\RuleVersion;

final class RuleRepository
{
    public function contractsDir(): string
    {
        return rtrim((string) env('DREAMA_CONTRACTS_DIR', base_path('../dreama-contracts')), '/');
    }

    /** @return array<string, mixed> */
    public function currentRaw(): array
    {
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('rule_versions')) {
                $live = RuleVersion::query()
                    ->where('status', 'live')
                    ->latest('published_at')
                    ->first();

                if ($live !== null && is_array($live->rules)) {
                    return $live->rules;
                }
            }
        } catch (\Throwable) {
            // Fall back to canonical contracts JSON if DB is unavailable
        }

        $path = $this->contractsDir() . '/rules/drid-2.0.0.json';
        if (!is_file($path)) {
            throw new \RuntimeException("Live DRID rules file not found at {$path}");
        }

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public function currentRuleSet(): RuleSet
    {
        return RuleSet::fromArray($this->currentRaw());
    }
}
