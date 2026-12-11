<?php

use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BlacklistDeltaController;
use App\Http\Controllers\Api\CartonController;
use App\Http\Controllers\Api\CustomerAuthController;
use App\Http\Controllers\Api\DeviceAttestationController;
use App\Http\Controllers\Api\FactoryPairingController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\IotController;
use App\Http\Controllers\Api\McpController;
use App\Http\Controllers\Api\NfcPayloadController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OfflineBlacklistController;
use App\Http\Controllers\Api\PackingController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\RecallController;
use App\Http\Controllers\Api\ReworkController;
use App\Http\Controllers\Api\VerificationController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->middleware('throttle:triproof-api');

Route::post('/auth/login', [AuthController::class, 'login'])
    ->middleware('throttle:triproof-login');

Route::prefix('auth/customer')->group(function () {
    Route::post('/register', [CustomerAuthController::class, 'register'])
        ->middleware('throttle:triproof-login');
    Route::post('/login', [CustomerAuthController::class, 'login'])
        ->middleware('throttle:triproof-login');

    Route::middleware(['api.auth', 'role:customer', 'throttle:triproof-api'])->group(function () {
        Route::get('/me', [CustomerAuthController::class, 'me']);
        Route::get('/scans', [CustomerAuthController::class, 'scans']);
    });
});

Route::post('/iot/nfc-verify', [IotController::class, 'nfcVerify'])
    ->middleware(['iot.device', 'throttle:triproof-verify']);

Route::get('/blacklist/delta', BlacklistDeltaController::class)
    ->middleware('throttle:triproof-api');
Route::get('/notifications/{deviceToken}', [NotificationController::class, 'index'])
    ->middleware('throttle:triproof-api');
Route::post('/verify/online-crosscheck', [VerificationController::class, 'onlineCrosscheck'])
    ->middleware(['api.optional', 'throttle:triproof-verify']);

Route::middleware(['api.auth', 'throttle:triproof-api'])->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::get('/offline-blacklist', OfflineBlacklistController::class);
    Route::post('/devices/attest', [DeviceAttestationController::class, 'store']);
    Route::post('/cartons/aggregate', [CartonController::class, 'aggregate']);
    Route::get('/cartons/{cartonSerial}/verify', [CartonController::class, 'verify']);

    Route::get('/orders', [PurchaseOrderController::class, 'index']);
    Route::post('/orders', [PurchaseOrderController::class, 'store']);
    Route::post('/orders/generate-batch', [PurchaseOrderController::class, 'generateBatch']);
    Route::get('/orders/{po}/merkle', [PurchaseOrderController::class, 'merkle']);
    Route::get('/serials/{serial}/nfc-payload', [NfcPayloadController::class, 'show'])
        ->where('serial', '.*')
        ->middleware('throttle:triproof-export');

    Route::post('/factory/pair-labels', [FactoryPairingController::class, 'store'])
        ->middleware(['role:factory_qa,factory_worker,factory_admin,admin', 'throttle:triproof-verify']);

    Route::post('/units/pack-batch', [PackingController::class, 'pack']);
    Route::post('/recall/trigger', [RecallController::class, 'trigger']);
    Route::post('/rework/reconcile', [ReworkController::class, 'reconcile']);

    Route::post('/notifications/mark-read', [NotificationController::class, 'markRead']);
});

Route::middleware(['api.auth', 'throttle:triproof-verify'])->group(function () {
    Route::post('/verify/transfer-ticket', [VerificationController::class, 'transferTicket']);
});

Route::middleware(['mcp.auth', 'throttle:triproof-mcp'])->group(function () {
    Route::post('/mcp', McpController::class);
});

Route::middleware(['api.auth', 'throttle:triproof-export'])->group(function () {
    Route::get('/orders/{po}/export', [PurchaseOrderController::class, 'export'])->name('api.orders.export');
});

Route::middleware(['api.auth', 'throttle:triproof-ai'])->group(function () {
    Route::post('/ai/analyze', [AiController::class, 'analyze']);
    Route::post('/ai/ask-docs', [AiController::class, 'askDocs']);
});
