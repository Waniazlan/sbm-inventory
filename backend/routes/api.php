<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BranchItemController;
use App\Http\Controllers\BranchStockController;
use App\Http\Controllers\CatalogueController;
use App\Http\Controllers\IntegrationController;
use App\Http\Controllers\ItemLookupController;
use App\Http\Controllers\LabelSettingsController;
use App\Http\Controllers\LoginBackgroundController;
use App\Http\Controllers\ProfilePictureController;
use App\Http\Controllers\RepairUsageReversalController;
use App\Http\Controllers\ReportOverviewController;
use App\Http\Controllers\SalesCatalogueController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\SupplierReturnController;
use App\Services\Ledger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('login-background', [LoginBackgroundController::class, 'show']);
    Route::get('login-background/media/{token}', [LoginBackgroundController::class, 'media'])->whereUuid('token')->name('login-background.media');
    Route::post('auth/login', [AuthController::class, 'login'])->middleware(['web', 'throttle:login']);
    Route::middleware(['auth:sanctum', 'active', 'throttle:120,1'])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::put('auth/profile', [AuthController::class, 'updateProfile']);
        Route::post('auth/profile/picture', [ProfilePictureController::class, 'store']);
        Route::delete('auth/profile/picture', [ProfilePictureController::class, 'destroy']);
        Route::get('auth/profile/picture/{token}', [ProfilePictureController::class, 'show'])->whereUuid('token')->name('profile.picture');
        Route::put('auth/password', [AuthController::class, 'updatePassword'])->middleware('throttle:6,1,password-change:');
        Route::post('auth/logout', [AuthController::class, 'logout'])->middleware('web');
        Route::get('dashboard', [StockController::class, 'dashboard']);
        Route::get('metadata', [CatalogueController::class, 'metadata']);
        Route::get('items', [CatalogueController::class, 'index']);
        Route::get('items/options', [CatalogueController::class, 'options']);
        Route::get('items/lookup', ItemLookupController::class);
        Route::get('items/{item}', [CatalogueController::class, 'show'])->whereNumber('item');
        Route::get('items/{item}/units', [CatalogueController::class, 'units'])->whereNumber('item');
        Route::get('branch-stock', [BranchStockController::class, 'index']);
        Route::get('movements', [StockController::class, 'index']);
        Route::post('movements', [StockController::class, 'post']);
        Route::middleware('admin')->group(function () {
            Route::get('supplier-returns/lookup', [SupplierReturnController::class, 'lookup']);
            Route::get('supplier-returns', [SupplierReturnController::class, 'index']);
            Route::post('supplier-returns', [SupplierReturnController::class, 'store']);
            Route::put('supplier-returns/{supplierReturn}', [SupplierReturnController::class, 'update'])->whereNumber('supplierReturn');
            Route::get('transfers', [StockTransferController::class, 'index']);
            Route::post('transfers', [StockTransferController::class, 'store']);
            Route::get('transfers/branches', [StockTransferController::class, 'branches']);
            Route::get('transfers/incoming', [StockTransferController::class, 'incoming']);
            Route::post('transfers/incoming/{uuid}/receive', [StockTransferController::class, 'receive'])->whereUuid('uuid');
            Route::post('transfers/incoming/{uuid}/reject', [StockTransferController::class, 'reject'])->whereUuid('uuid');
            Route::post('transfers/{transfer}/cancel', [StockTransferController::class, 'cancel'])->whereNumber('transfer');
            Route::get('settings/labels', [LabelSettingsController::class, 'show']);
            Route::put('settings/labels', [LabelSettingsController::class, 'update']);
            Route::post('settings/login-background', [LoginBackgroundController::class, 'store']);
            Route::delete('settings/login-background', [LoginBackgroundController::class, 'destroy']);
            Route::get('items/{item}/batches', [CatalogueController::class, 'batches'])->whereNumber('item');
            Route::get('items/branch-search', [BranchItemController::class, 'index']);
            Route::post('items/{item}/branches', [BranchItemController::class, 'send'])->whereNumber('item');
            Route::post('items', [CatalogueController::class, 'save']);
            Route::post('items/generate-barcode', [CatalogueController::class, 'generateBarcode']);
            Route::put('items/{item}/supplier-stock', [CatalogueController::class, 'editSupplierStock'])->whereNumber('item');
            Route::put('items/{item}', [CatalogueController::class, 'save'])->whereNumber('item');
            Route::delete('items/{item}', [CatalogueController::class, 'destroy'])->whereNumber('item')->withTrashed();
            Route::post('metadata/{kind}', [CatalogueController::class, 'createMetadata']);
            Route::get('users', [CatalogueController::class, 'users']);
            Route::post('users', [CatalogueController::class, 'saveUser']);
            Route::put('users/{user}', [CatalogueController::class, 'saveUser']);
            Route::get('reports', [StockController::class, 'report']);
            Route::get('reports/overview', ReportOverviewController::class);
            Route::get('audit', [StockController::class, 'audit']);
            Route::get('integrations', [IntegrationController::class, 'events']);
        });
    });
    Route::middleware(['integration:sales', 'throttle:120,1'])->group(function () {
        Route::get('health', fn () => ['status' => 'ok']);
        Route::get('products/metadata', [SalesCatalogueController::class, 'metadata']);
        Route::post('products/with-stock', [SalesCatalogueController::class, 'store']);
        Route::get('products', [IntegrationController::class, 'products']);
        Route::get('products/{item}/units', [IntegrationController::class, 'units'])->whereNumber('item');
        Route::get('products/{item}', [IntegrationController::class, 'productShow']);
        Route::post('stock/validate', [IntegrationController::class, 'validateStock']);
        Route::post('stock/{direction}', [IntegrationController::class, 'post'])->whereIn('direction', ['in', 'out']);
    });
    // Other branches' Inventory apps read this branch's stock; several staff pages can ask at once.
    Route::post('peer/stock', [BranchStockController::class, 'share'])->middleware(['integration:peer', 'throttle:600,1']);
    Route::middleware(['integration:peer', 'throttle:600,1'])->group(function () {
        Route::post('peer/items', [BranchItemController::class, 'share']);
        Route::post('peer/items/create', [BranchItemController::class, 'receive']);
        Route::post('peer/transfers', [StockTransferController::class, 'peerPending']);
        Route::post('peer/transfers/{uuid}/{step}', [StockTransferController::class, 'peerStep'])->whereUuid('uuid')->whereIn('step', ['claim', 'received', 'reject']);
    });
    Route::post('repair/usage/reverse', RepairUsageReversalController::class)->middleware(['integration:repair', 'throttle:120,1']);
    Route::post('repair/usage', fn (Request $r, Ledger $l) => app(IntegrationController::class)->post($r, $l, 'out'))->middleware(['integration:repair', 'throttle:120,1']);
});
