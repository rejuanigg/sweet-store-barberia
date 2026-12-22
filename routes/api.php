<?php

use App\Http\Controllers\Api\AppointmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BarberController;
use App\Http\Controllers\Api\BrandingController;
use App\Http\Controllers\Api\BusinessController;
use App\Http\Controllers\Api\CalificationController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ImageController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PushSubscriptionController;
use App\Http\Controllers\Api\SectionController;
use App\Http\Controllers\Api\ShopController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;


Route::get('/products/featured', [ProductController::class, 'featured']);

Route::apiResource('products.califications', CalificationController::class)->only('index');
Route::apiResource('sections', SectionController::class)->only('index');
Route::apiResource('categories', CategoryController::class)->only('index');
Route::apiResource('products', ProductController::class)->only('index', 'show');
Route::apiResource('stocks', StockController::class)->only('index');
Route::apiResource('images', ImageController::class)->only('index');

Route::get('/businesses', [BusinessController::class, 'index']);
Route::get('/businesses/{business}', [BusinessController::class, 'show']);
Route::get('/shops', [ShopController::class, 'index']);
Route::get('/shops/{shop}', [ShopController::class, 'show']);
Route::get('/shops/{shop}/barbers', [ShopController::class, 'barbers']);
Route::get('/shops/{shop}/barbers/available', [ShopController::class, 'availableBarbers']);

Route::post('/register', [UserController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::patch('/edit_profile', [UserController::class, 'update']);
    Route::patch('/password', [UserController::class, 'change_password']);
    Route::delete('/delete_profile', [UserController::class, 'destroy']);

    Route::patch('/users/{user}/role',[UserController::class, 'updateRole'])
        ->middleware('role:owner');

    Route::patch('/products/{product}/featured', [ProductController::class, 'toggleFeatured'])
        ->middleware('role:owner,employed');

    Route::apiResource('sections', SectionController::class)
        ->middleware('role:owner,employed')
        ->only('store', 'update', 'destroy');

    Route::apiResource('categories', CategoryController::class)
        ->middleware('role:owner,employed')
        ->only('store', 'update', 'destroy');

    Route::apiResource('products', ProductController::class)
        ->middleware('role:owner,employed')
        ->only('store', 'update', 'destroy');

    Route::apiResource('stocks', StockController::class)
        ->middleware('role:owner,employed')
        ->only('store', 'update', 'destroy');

    Route::apiResource('images', ImageController::class)
        ->middleware('role:owner,employed')
        ->only('store', 'update', 'destroy');

    Route::get('/orders/recent', [OrderController::class, 'recent'])->middleware('role:owner,employed');
    Route::get('/orders/active', [OrderController::class, 'active']);
    Route::get('/orders/historical', [OrderController::class, 'historical']);
    Route::patch('/orders/{order}/cancel', [OrderController::class, 'cancel']);
    Route::patch('/orders/{order}', [OrderController::class, 'update'])->middleware('role:owner,employed');

    Route::apiResource('orders', OrderController::class)->only('store', 'show', 'index');

    Route::apiResource('products.califications', CalificationController::class)
        ->only('store', 'update', 'destroy');

    // Barbería y sucursales: solo el owner
    Route::middleware('role:owner')->group(function () {
        Route::post('/businesses', [BusinessController::class, 'store']);
        Route::patch('/businesses/{business}', [BusinessController::class, 'update']);
        Route::post('/businesses/{business}/branding', [BrandingController::class, 'update']);
        Route::delete('/businesses/{business}/branding/{asset}', [BrandingController::class, 'destroy']);
        Route::post('/shops', [ShopController::class, 'store']);
        Route::delete('/shops/{shop}', [ShopController::class, 'destroy']);
        Route::post('/shops/{shop}/manager', [ShopController::class, 'assignManager']);
        Route::delete('/shops/{shop}/manager', [ShopController::class, 'removeManager']);
    });

    // Personal de una sucursal: el owner (todas) o el gerente (la suya)
    Route::middleware('role:owner,manager')->group(function () {
        Route::patch('/shops/{shop}', [ShopController::class, 'update']);
        Route::get('/shops/{shop}/staff', [ShopController::class, 'staff']);
        Route::post('/shops/{shop}/barbers', [ShopController::class, 'addBarber']);
        Route::delete('/shops/{shop}/barbers/{user}', [ShopController::class, 'removeBarber']);
    });

    // Panel del barbero
    Route::middleware('role:employed')->prefix('barber')->group(function () {
        Route::get('/schedule', [BarberController::class, 'schedule']);
        Route::put('/schedule', [BarberController::class, 'updateSchedule']);
        Route::patch('/availability', [BarberController::class, 'updateAvailability']);
    });

    // Turnos
    Route::get('/appointments', [AppointmentController::class, 'index']);
    Route::post('/appointments', [AppointmentController::class, 'store'])->middleware('role:client');
    Route::get('/appointments/{appointment}', [AppointmentController::class, 'show']);
    Route::patch('/appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])->middleware('role:client');
    Route::patch('/appointments/{appointment}/status', [AppointmentController::class, 'updateStatus'])->middleware('role:owner,manager,employed');
    Route::patch('/appointments/{appointment}/duration', [AppointmentController::class, 'updateDuration'])->middleware('role:owner,manager,employed');

    // Notificaciones
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::get('/notification-preferences', [NotificationController::class, 'preferences']);
    Route::patch('/notification-preferences', [NotificationController::class, 'updatePreferences']);

    // Web Push
    Route::get('/push/public-key', [PushSubscriptionController::class, 'publicKey']);
    Route::post('/push-subscriptions', [PushSubscriptionController::class, 'store']);
    Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy']);
});
