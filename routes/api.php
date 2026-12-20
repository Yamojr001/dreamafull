<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\RuleController;
use Illuminate\Support\Facades\Route;

Route::get('/rules/current', [RuleController::class, 'current'])->name('v1.rules.current');
