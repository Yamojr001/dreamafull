<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

final class RuleController extends Controller
{
    public function current(): JsonResponse
    {
        $contractsDir = env('DREAMA_CONTRACTS_DIR', base_path('../dreama-contracts'));
        $path = rtrim((string) $contractsDir, '/') . '/rules/drid-2.0.0.json';

        if (!is_file($path)) {
            return response()->json(['message' => 'Live DRID rules file not found.'], 503);
        }

        /** @var array<string, mixed> $rules */
        $rules = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return response()->json($rules)->header('Cache-Control', 'public, max-age=300');
    }
}
