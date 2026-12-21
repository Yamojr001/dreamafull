<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\RuleRepository;
use Illuminate\Http\JsonResponse;

final class RuleController extends Controller
{
    public function __construct(private readonly RuleRepository $rules) {}

    public function current(): JsonResponse
    {
        return response()
            ->json($this->rules->currentRaw())
            ->header('Cache-Control', 'public, max-age=300');
    }
}
