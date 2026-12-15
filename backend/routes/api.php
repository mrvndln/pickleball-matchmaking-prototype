<?php

use App\Http\Controllers\Api\AdminSubscriptionTransactionController;
use App\Http\Controllers\Api\AdminTenantController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\GameMatchController;
use App\Http\Controllers\Api\PlayerController;
use App\Http\Controllers\Api\PlaySessionController;
use App\Http\Controllers\Api\PublicDisplayController;
use App\Http\Controllers\Api\SubscriptionPlanController;
use App\Http\Controllers\Api\SessionTeamController;
use App\Http\Controllers\Api\StandingsController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\CourtController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\TenantController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::get('/public/sessions/{publicToken}', [PublicDisplayController::class, 'show'])->middleware('throttle:60,1');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::get('/tenants', [TenantController::class, 'index']);
        Route::get('/subscription-plans', [SubscriptionPlanController::class, 'index']);
        Route::post('/tenants/{tenant}/subscription-request', [TenantController::class, 'requestSubscription']);

        Route::prefix('/admin')->middleware('platform.admin')->group(function () {
            Route::get('/subscription-plans', [SubscriptionPlanController::class, 'adminIndex']);
            Route::post('/subscription-plans', [SubscriptionPlanController::class, 'store']);
            Route::patch('/subscription-plans/{subscriptionPlan}', [SubscriptionPlanController::class, 'update']);
            Route::delete('/subscription-plans/{subscriptionPlan}', [SubscriptionPlanController::class, 'destroy']);
            Route::get('/transactions/export', [AdminSubscriptionTransactionController::class, 'export']);
            Route::get('/transactions', [AdminSubscriptionTransactionController::class, 'index']);
            Route::get('/tenants', [AdminTenantController::class, 'index']);
            Route::post('/tenants', [AdminTenantController::class, 'store']);
            Route::patch('/tenants/{tenant}', [AdminTenantController::class, 'update']);
            Route::delete('/tenants/{tenant}', [AdminTenantController::class, 'destroy']);
        });

        Route::prefix('/tenants/{tenant}')
            ->middleware('tenant.member')
            ->group(function () {
                Route::get('/sessions', [PlaySessionController::class, 'index']);
                Route::post('/sessions', [PlaySessionController::class, 'store']);
                Route::get('/sessions/{session}', [PlaySessionController::class, 'show']);
                Route::patch('/sessions/{session}', [PlaySessionController::class, 'update']);
                Route::post('/sessions/{session}/restart', [PlaySessionController::class, 'restart']);

                Route::get('/sessions/{session}/players', [PlayerController::class, 'index']);
                Route::post('/sessions/{session}/players', [PlayerController::class, 'store']);
                Route::patch('/sessions/{session}/players/{player}', [PlayerController::class, 'update']);
                Route::delete('/sessions/{session}/players/{player}', [PlayerController::class, 'destroy']);

                Route::get('/sessions/{session}/teams', [SessionTeamController::class, 'index']);
                Route::post('/sessions/{session}/teams/shuffle', [SessionTeamController::class, 'shuffle']);
                Route::post('/sessions/{session}/teams', [SessionTeamController::class, 'store']);
                Route::patch('/sessions/{session}/teams/{team}', [SessionTeamController::class, 'update']);
                Route::delete('/sessions/{session}/teams/{team}', [SessionTeamController::class, 'destroy']);
                Route::post('/sessions/{session}/teams/lock', [SessionTeamController::class, 'lock']);

                Route::get('/sessions/{session}/standings', [StandingsController::class, 'index']);
                Route::get('/sessions/{session}/reports', [ReportController::class, 'show']);
                Route::get('/sessions/{session}/audit-log', [AuditLogController::class, 'index']);
                Route::get('/sessions/{session}/courts', [CourtController::class, 'index']);
                Route::post('/sessions/{session}/courts', [CourtController::class, 'store']);
                Route::patch('/sessions/{session}/courts/{court}', [CourtController::class, 'update']);
                Route::delete('/sessions/{session}/courts/{court}', [CourtController::class, 'destroy']);
                Route::post('/sessions/{session}/matches/auto-assign-courts', [CourtController::class, 'autoAssign']);

                Route::get('/sessions/{session}/matches', [GameMatchController::class, 'index']);
                Route::post('/sessions/{session}/matches/generate', [GameMatchController::class, 'generate']);
                Route::post('/sessions/{session}/matches/manual', [GameMatchController::class, 'manual']);
                Route::post('/sessions/{session}/matches/advance', [GameMatchController::class, 'advance']);
                Route::post('/sessions/{session}/matches/{match}/start', [GameMatchController::class, 'start']);
                Route::post('/sessions/{session}/matches/{match}/score', [GameMatchController::class, 'changeScore']);
                Route::post('/sessions/{session}/matches/{match}/end', [GameMatchController::class, 'end']);
                Route::post('/sessions/{session}/matches/{match}/forfeit', [GameMatchController::class, 'forfeit']);
                Route::post('/sessions/{session}/matches/{match}/cancel', [GameMatchController::class, 'cancel']);
                Route::post('/sessions/{session}/matches/{match}/correct-result', [GameMatchController::class, 'correctResult']);
                Route::post('/sessions/{session}/matches/{match}/schedule', [CourtController::class, 'schedule']);
            });
    });
});
