<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\AdminAuditController;
use App\Http\Controllers\Api\V1\Admin\AdminChangesController;
use App\Http\Controllers\Api\V1\Admin\AdminMessageController;
use App\Http\Controllers\Api\V1\Admin\AdminOverviewController;
use App\Http\Controllers\Api\V1\Admin\AdminRuleController;
use App\Http\Controllers\Api\V1\Admin\AdminUserController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ChangeCheckinController;
use App\Http\Controllers\Api\V1\ConsentController;
use App\Http\Controllers\Api\V1\DoctorPortalController;
use App\Http\Controllers\Api\V1\GlucoseLogController;
use App\Http\Controllers\Api\V1\OgttController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\RuleController;
use App\Http\Controllers\Api\V1\ScreeningController;
use App\Http\Controllers\Api\V1\ShareController;
use Illuminate\Support\Facades\Route;

// Public endpoints
Route::get('/rules/current', [RuleController::class, 'current'])->name('v1.rules.current');
Route::post('/doctor/register', [DoctorPortalController::class, 'register'])->middleware('throttle:login');

Route::prefix('auth')->group(function (): void {
    Route::post('/request-otp', [AuthController::class, 'requestOtp'])->middleware('throttle:otp');
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
});

// Authenticated user & staff endpoints
Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/consents', [ConsentController::class, 'store']);

    // Screenings & offline sync
    Route::get('/screenings', [ScreeningController::class, 'index']);
    Route::post('/screenings', [ScreeningController::class, 'store']);
    Route::post('/screenings/sync', [ScreeningController::class, 'sync']);
    Route::get('/screenings/{id}', [ScreeningController::class, 'show']);

    // OGTT lifecycle
    Route::get('/ogtt', [OgttController::class, 'index']);
    Route::post('/ogtt', [OgttController::class, 'store']);
    Route::get('/ogtt/{id}', [OgttController::class, 'show']);
    Route::patch('/ogtt/{id}/baseline', [OgttController::class, 'baseline']);
    Route::patch('/ogtt/{id}/drink-started', [OgttController::class, 'drinkStarted']);
    Route::patch('/ogtt/{id}/second-reading', [OgttController::class, 'secondReading']);
    Route::post('/ogtt/{id}/abandon', [OgttController::class, 'abandon']);

    // Monitoring mode glucose logs
    Route::get('/glucose-logs', [GlucoseLogController::class, 'index']);
    Route::post('/glucose-logs', [GlucoseLogController::class, 'store']);

    // Profile & NDPR data rights
    Route::get('/me', [ProfileController::class, 'show']);
    Route::patch('/me', [ProfileController::class, 'update']);
    Route::post('/me/password', [ProfileController::class, 'updatePassword']);
    Route::get('/me/export', [ProfileController::class, 'export']);
    Route::get('/me/report', [ChangeCheckinController::class, 'report']);
    Route::delete('/me', [ProfileController::class, 'destroy']);

    // Change Check-in, Life Events, and Patient Insights
    Route::get('/change-events/pending', [ChangeCheckinController::class, 'pending']);
    Route::post('/change-events/{id}/respond', [ChangeCheckinController::class, 'respond']);
    Route::post('/change-events/{id}/snooze', [ChangeCheckinController::class, 'snooze']);
    Route::post('/change-events/{id}/dismiss', [ChangeCheckinController::class, 'dismiss']);
    Route::get('/life-events', [ChangeCheckinController::class, 'listLifeEvents']);
    Route::post('/life-events', [ChangeCheckinController::class, 'storeLifeEvent']);
    Route::get('/insights', [ChangeCheckinController::class, 'insights']);

    // Patient Doctor Sharing
    Route::get('/shares', [ShareController::class, 'index']);
    Route::post('/shares', [ShareController::class, 'store']);
    Route::delete('/shares/{id}', [ShareController::class, 'destroy']);
    Route::get('/shares/{id}/activity', [ShareController::class, 'activity']);

    // Verified External Doctor Portal
    Route::prefix('doctor')->group(function (): void {
        Route::post('/redeem', [DoctorPortalController::class, 'redeem']);
        Route::get('/patients', [DoctorPortalController::class, 'patients']);
        Route::get('/changes-to-review', [DoctorPortalController::class, 'changesToReview']);
        Route::get('/exports', [DoctorPortalController::class, 'exports']);
        Route::get('/patients/{id}/record', [DoctorPortalController::class, 'record']);
        Route::post('/patients/{id}/export', [DoctorPortalController::class, 'export']);
    });

    // Role-scoped Admin APIs
    Route::prefix('admin')->group(function (): void {
        Route::get('/overview', [AdminOverviewController::class, 'overview']);
        Route::get('/screenings', [AdminOverviewController::class, 'screenings']);
        Route::get('/ogtt', [AdminOverviewController::class, 'ogtt']);
        Route::get('/alerts', [AdminOverviewController::class, 'alerts']);
        Route::patch('/alerts/{id}', [AdminOverviewController::class, 'reviewAlert']);
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::patch('/users/{id}/roles', [AdminUserController::class, 'updateRoles']);
        Route::patch('/users/{id}/status', [AdminUserController::class, 'updateStatus']);

        Route::get('/changes/overview', [AdminChangesController::class, 'overview']);
        Route::get('/changes/factors', [AdminChangesController::class, 'factors']);
        Route::get('/changes/quality', [AdminChangesController::class, 'quality']);
        Route::get('/changes/tuning', [AdminChangesController::class, 'tuning']);
        Route::get('/doctors', [AdminChangesController::class, 'doctors']);
        Route::post('/doctors/{id}/verify', [AdminChangesController::class, 'verifyDoctor']);

        Route::get('/rules', [AdminRuleController::class, 'index']);
        Route::post('/rules', [AdminRuleController::class, 'store']);
        Route::post('/rules/{id}/submit', [AdminRuleController::class, 'submit']);
        Route::post('/rules/{id}/approve', [AdminRuleController::class, 'approve']);
        Route::post('/rules/{id}/publish', [AdminRuleController::class, 'publish']);

        Route::get('/messages', [AdminMessageController::class, 'index']);
        Route::put('/messages', [AdminMessageController::class, 'upsert']);

        Route::get('/audit-log', [AdminAuditController::class, 'auditLog']);
        Route::post('/reports', [AdminAuditController::class, 'createReport']);
    });
});
