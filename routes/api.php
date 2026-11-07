<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SyncController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('health', [SyncController::class, 'health'])->middleware('throttle:60,1');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1');
    Route::middleware(['auth:sanctum', 'mobile.token', 'throttle:120,1'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('products', [SyncController::class, 'products'])->middleware('abilities:products:read');
        Route::post('sync/pull', [SyncController::class, 'pull'])->middleware('abilities:sync:read');
        Route::post('sales', [SyncController::class, 'sale'])->middleware('abilities:sales:write');
        Route::get('sales', [SyncController::class, 'sales'])->middleware('abilities:sales:read');
        Route::get('reports/sales', [SyncController::class, 'report'])->middleware(['abilities:reports:read', 'owner']);
        Route::post('inventory/purchases', [SyncController::class, 'purchase'])->middleware(['abilities:inventory:write', 'owner']);
        Route::post('inventory/waste', [SyncController::class, 'waste'])->middleware(['abilities:inventory:write', 'owner']);
    });
});
