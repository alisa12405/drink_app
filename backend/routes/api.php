<?php

use App\Enums\AppSurface;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DiningTableController;
use App\Http\Controllers\Api\DrinkController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PreferenceController;
use App\Http\Controllers\Api\RatingController;
use App\Http\Controllers\Api\RecommendationController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SystemHealthController;
use App\Http\Controllers\Api\ToppingController;
use Illuminate\Support\Facades\Route;

$surface = AppSurface::current();

Route::prefix('auth')->group(function () use ($surface) {
    if ($surface->allowsPublic()) {
        Route::post('register', [AuthController::class, 'register'])
            ->middleware('surface:public');
    }

    Route::post('login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1');

    Route::middleware(['auth:sanctum', 'active', 'surface.token'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
    });
});

Route::get('health', [SystemHealthController::class, 'publicHealth']);
Route::get('drinks/{drink}/image', [DrinkController::class, 'image']);

Route::middleware(['auth:sanctum', 'active', 'surface.token'])->group(function () {
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::patch('notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::patch('notifications/{notification}/read', [NotificationController::class, 'markAsRead']);
});

if ($surface->allowsPublic()) {
    Route::middleware('surface:public')->group(function () {
        Route::get('drinks', [DrinkController::class, 'index']);
        Route::get('drinks/{drink}/related', [DrinkController::class, 'related']);
        Route::get('drinks/{drink}', [DrinkController::class, 'show']);
        Route::get('toppings', [ToppingController::class, 'index']);
        Route::get('tables/{code}', [DiningTableController::class, 'showPublic'])
            ->middleware('throttle:60,1');
        Route::get('orders/track/{trackingToken}', [OrderController::class, 'track'])
            ->middleware('throttle:30,1');
        Route::post('orders/track/{trackingToken}/verify-payment', [PaymentController::class, 'verifyTrackedPayment'])
            ->middleware('throttle:20,1');
        Route::post('payments/webhook/{provider}', [PaymentController::class, 'webhook'])
            ->middleware('throttle:60,1');
        Route::get('recommendation-context', [RecommendationController::class, 'context'])
            ->middleware('throttle:api-context');
        Route::post('orders', [OrderController::class, 'store'])
            ->middleware(['auth.optional', 'active', 'surface.token', 'throttle:api-orders']);

        Route::middleware(['auth:sanctum', 'active', 'surface.token'])->group(function () {
            Route::get('recommendations', [RecommendationController::class, 'index'])
                ->middleware('throttle:recommendations');
            Route::post('recommendations/ask', [RecommendationController::class, 'ask'])
                ->middleware('throttle:recommendations');
            Route::post('recommendations/{recommendationLog}/events', [RecommendationController::class, 'storeEvent'])
                ->middleware('throttle:60,1');

            Route::get('preferences', [PreferenceController::class, 'show']);
            Route::put('preferences', [PreferenceController::class, 'update']);

            Route::get('orders/history', [OrderController::class, 'history']);
            Route::get('orders/{order}', [OrderController::class, 'show']);
            Route::patch('orders/{order}/cancel', [OrderController::class, 'cancel']);

            Route::post('ratings', [RatingController::class, 'store']);
            Route::get('ratings', [RatingController::class, 'index']);
        });
    });
}

if ($surface->allowsAdmin()) {
    Route::middleware(['surface:admin', 'auth:sanctum', 'active', 'surface.token', 'role:admin'])
        ->prefix('admin')
        ->group(function () {
            Route::get('users', [AdminUserController::class, 'index']);
            Route::put('users/{user}', [AdminUserController::class, 'update']);

            Route::get('drinks', [DrinkController::class, 'adminIndex']);
            Route::post('drinks/backfill-embeddings', [DrinkController::class, 'backfillEmbeddings']);
            Route::get('drinks/{drink}', [DrinkController::class, 'adminShow']);
            Route::post('drinks', [DrinkController::class, 'store']);
            Route::post('drinks/{drink}/image', [DrinkController::class, 'uploadImage']);
            Route::put('drinks/{drink}', [DrinkController::class, 'update']);
            Route::delete('drinks/{drink}', [DrinkController::class, 'destroy']);

            Route::get('orders', [OrderController::class, 'adminIndex']);
            Route::get('orders/{order}', [OrderController::class, 'adminShow']);
            Route::patch('orders/{order}/status', [OrderController::class, 'updateStatus']);
            Route::patch('orders/{order}/payment', [PaymentController::class, 'markCashPaid']);
            Route::post('payments/{payment}/simulate-paid', [PaymentController::class, 'simulatePaid']);
            Route::get('kds/orders', [OrderController::class, 'kdsIndex']);

            Route::get('toppings', [ToppingController::class, 'adminIndex']);
            Route::post('toppings', [ToppingController::class, 'store']);
            Route::put('toppings/{topping}', [ToppingController::class, 'update']);
            Route::delete('toppings/{topping}', [ToppingController::class, 'destroy']);

            Route::get('tables', [DiningTableController::class, 'adminIndex']);
            Route::post('tables', [DiningTableController::class, 'store']);
            Route::put('tables/{table}', [DiningTableController::class, 'update']);
            Route::delete('tables/{table}', [DiningTableController::class, 'destroy']);

            Route::get('reports/overview', [ReportController::class, 'overview']);
            Route::get('reports/peak-hours', [ReportController::class, 'peakHours']);
            Route::get('reports/weather-correlation', [ReportController::class, 'weatherCorrelation']);
            Route::get('reports/best-selling-drinks', [ReportController::class, 'bestSellingDrinks']);
            Route::get('reports/recommendation-effectiveness', [ReportController::class, 'recommendationEffectiveness']);
            Route::get('reports/ab-comparison', [ReportController::class, 'abComparison']);
            Route::get('reports/recommendation-logs', [ReportController::class, 'recommendationLogs']);
            Route::get('reports/recommendation-logs/{log}', [ReportController::class, 'showRecommendationLog']);
            Route::get('reports/export', [ReportController::class, 'export']);
            Route::get('system/health', [SystemHealthController::class, 'adminHealth']);
        });
}
