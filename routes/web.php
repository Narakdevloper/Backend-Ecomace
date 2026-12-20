<?php

use App\Http\Controllers\AdminCatalogController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminFinanceController;
use App\Http\Controllers\AdminOrderController;
use App\Http\Controllers\AdminPanelController;
use App\Http\Controllers\AdminSellerApplicationController;
use App\Http\Controllers\AdminSellerIdCardController;
use App\Http\Controllers\SellerWebController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {

    return view('welcome');
});

Route::prefix('admin')->group(function () {
    Route::get('/login', [AdminPanelController::class, 'loginForm'])->name('login');
    Route::post('/login', [AdminPanelController::class, 'login'])->middleware('throttle:5,1')->name('admin.login');
    Route::middleware(['auth', 'admin'])->name('admin.')->group(function () {
        Route::post('/logout', [AdminPanelController::class, 'logout'])->name('logout');
        Route::get('/', AdminDashboardController::class)->name('dashboard');
        Route::get('/orders', [AdminOrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/{order}', [AdminOrderController::class, 'show'])->name('orders.show');
        Route::patch('/orders/{order}/status', [AdminOrderController::class, 'updateStatus'])->name('orders.status');
        Route::get('/products', [AdminCatalogController::class, 'products'])->name('products.index');
        Route::post('/products', [AdminCatalogController::class, 'store'])->name('products.store');
        Route::patch('/products/{product}', [AdminCatalogController::class, 'update'])->name('products.update');
        Route::delete('/products/{product}', [AdminCatalogController::class, 'destroy'])->name('products.destroy');
        Route::get('/categories', [AdminCatalogController::class, 'categories'])->name('categories.index');
        Route::post('/categories', [AdminCatalogController::class, 'storeCategory'])->name('categories.store');
        Route::patch('/categories/{category}', [AdminCatalogController::class, 'updateCategory'])->name('categories.update');
        Route::delete('/categories/{category}', [AdminCatalogController::class, 'destroyCategory'])->name('categories.destroy');
        Route::get('/customers', [AdminCatalogController::class, 'customers'])->name('customers.index');
        Route::get('/seller-applications', [AdminSellerApplicationController::class, 'index'])->name('seller-applications.index');
        Route::get('/seller-applications/{application}/id-card', [AdminSellerIdCardController::class, 'show'])->name('seller-applications.id-card');
        Route::patch('/seller-applications/{application}', [AdminSellerApplicationController::class, 'decide'])->name('seller-applications.decide');
        Route::get('/finance', [AdminFinanceController::class, 'index'])->name('finance.index');
        Route::post('/orders/{order}/refund', [AdminFinanceController::class, 'refund'])->name('orders.refund');
        Route::post('/cod-collections/{collection}/reconcile', [AdminFinanceController::class, 'reconcileCod'])->name('cod-collections.reconcile');
        Route::patch('/payouts/{payout}', [AdminFinanceController::class, 'reviewPayout'])->name('payouts.review');
        Route::get('/sellers', [AdminFinanceController::class, 'sellers'])->name('sellers.index');
        Route::patch('/sellers/{store}/commission', [AdminFinanceController::class, 'updateCommission'])->name('sellers.commission');
        Route::get('/promotions', [AdminCatalogController::class, 'promotions'])->name('promotions.index');
        Route::post('/promotions', [AdminCatalogController::class, 'storePromotion'])->name('promotions.store');
        Route::patch('/promotions/{promotion}', [AdminCatalogController::class, 'updatePromotion'])->name('promotions.update');
        Route::delete('/promotions/{promotion}', [AdminCatalogController::class, 'destroyPromotion'])->name('promotions.destroy');
    });
});

Route::prefix('seller')->middleware(['auth', 'seller'])->name('seller.')->group(function () {
    Route::post('/logout', [SellerWebController::class, 'logout'])->name('logout');
    Route::get('/', [SellerWebController::class, 'dashboard'])->name('dashboard');
    Route::get('/products', [SellerWebController::class, 'products'])->name('products.index');
    Route::post('/products', [SellerWebController::class, 'createProduct'])->name('products.store');
    Route::patch('/products/{product}', [SellerWebController::class, 'updateProduct'])->name('products.update');
    Route::delete('/products/{product}', [SellerWebController::class, 'deleteProduct'])->name('products.destroy');
    Route::get('/orders', [SellerWebController::class, 'orders'])->name('orders.index');
    Route::patch('/orders/{sellerOrder}/status', [SellerWebController::class, 'updateOrderStatus'])->name('orders.status');
    Route::get('/earnings', [SellerWebController::class, 'earnings'])->name('earnings.index');
    Route::get('/payouts', [SellerWebController::class, 'payouts'])->name('payouts.index');
    Route::post('/payouts', [SellerWebController::class, 'requestPayout'])->name('payouts.store');
});
Route::get('/seller/login', [SellerWebController::class, 'loginForm'])->name('seller.login');
Route::post('/seller/login', [SellerWebController::class, 'login'])->middleware('throttle:5,1')->name('seller.login.submit');
