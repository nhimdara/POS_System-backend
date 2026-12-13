<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CustomerDisplayController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Middleware\EnsureAdminRole;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('/customer-display', [CustomerDisplayController::class, 'show']);

Route::middleware(['auth:sanctum', EnsureUserIsActive::class])->group(function (): void {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/{product}', [ProductController::class, 'show']);
    Route::get('/categories', [CategoryController::class, 'index']);
    Route::get('/categories/{category}', [CategoryController::class, 'show']);

    Route::get('/orders', [OrderController::class, 'index']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::post('/orders', [OrderController::class, 'store']);

    // KHQR / Bakong Payment routes
    Route::get('/payments/config', [PaymentController::class, 'config']);
    Route::post('/payments/khqr', [PaymentController::class, 'storeKhqr']);
    Route::get('/payments/{payment}', [PaymentController::class, 'show']);
    Route::post('/payments/{payment}/check', [PaymentController::class, 'checkStatus']);
    Route::post('/payments/{payment}/cancel', [PaymentController::class, 'cancel']);
    Route::post('/payments/{payment}/sandbox-confirm', [PaymentController::class, 'sandboxConfirm']);

    Route::get('/reports/summary', [ReportController::class, 'summary']);
    Route::get('/reports/top-products', [ReportController::class, 'topProducts']);

    Route::put('/customer-display', [CustomerDisplayController::class, 'update']);
    Route::post('/customer-display/reset', [CustomerDisplayController::class, 'reset']);

    Route::middleware(EnsureAdminRole::class)->group(function (): void {
        // Product management routes (Admin only)
        Route::post('/products', [ProductController::class, 'store']);
        Route::put('/products/{product}', [ProductController::class, 'update']);
        Route::post('/products/{product}/image', [ProductController::class, 'uploadImage']);
        Route::delete('/products/{product}/image', [ProductController::class, 'deleteImage']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);

        // Category management routes (Admin only)
        Route::post('/categories', [CategoryController::class, 'store']);
        Route::put('/categories/{category}', [CategoryController::class, 'update']);
        Route::delete('/categories/{category}', [CategoryController::class, 'destroy']);

        // Order management routes (Admin only)
        Route::post('/orders/{order}/void', [OrderController::class, 'void']);

        // Staff management routes (Admin only)
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::get('/users/{user}', [UserController::class, 'show']);
        Route::put('/users/{user}', [UserController::class, 'update']);
    });
});
