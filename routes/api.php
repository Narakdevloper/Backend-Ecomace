<?php

use App\Http\Controllers\AdminCustomerController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminOrderController;
use App\Http\Controllers\AdminSellerApplicationController;
use App\Http\Controllers\AdressController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CategoriesController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\SellerController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// ───────────── Public ─────────────
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);

Route::get('promotions', [PromotionController::class, 'index']);
Route::get('products', [ProductController::class, 'index']);
Route::get('products/{product}', [ProductController::class, 'show']);
Route::get('/products/{product}/reviews', [ReviewController::class, 'index']);
Route::get('/support/contact', fn () => response()->json([
    'phone' => config('app.admin_contact_phone'),
    'telegram_url' => config('app.admin_telegram_url'),
]));
Route::post('/payway/callback', [OrderController::class, 'paywayCallback']);

// ───────────── Logged-in users ─────────────
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/seller/application', [SellerController::class, 'application']);
    Route::post('/seller/applications', [SellerController::class, 'apply']);
    Route::middleware('seller')->prefix('seller')->group(function () {
        Route::get('/dashboard', [SellerController::class, 'dashboard']);
        Route::get('/products', [SellerController::class, 'products']);
        Route::post('/products', [SellerController::class, 'createProduct']);
        Route::patch('/products/{product}', [SellerController::class, 'updateProduct']);
        Route::delete('/products/{product}', [SellerController::class, 'deleteProduct']);
        Route::get('/orders', [SellerController::class, 'orders']);
        Route::patch('/orders/{order}/items/{item}/status', [SellerController::class, 'updateOrderItemStatus']);
        Route::get('/earnings', [SellerController::class, 'earnings']);
        Route::get('/payouts', [SellerController::class, 'payouts']);
        Route::post('/payouts', [SellerController::class, 'requestPayout']);
    });

    // Orders
    Route::get('/orders', [OrderController::class, 'index']);
    Route::post('/orders', [OrderController::class, 'store']);
    Route::post('/orders/{order}/pay', [OrderController::class, 'payWayQr']);
    Route::post('/orders/{order}/pay-khqr', [OrderController::class, 'payWayKhqr']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);

    // Cart
    Route::get('/cart', [CartController::class, 'show']);
    Route::delete('/cart', [CartController::class, 'clear']);
    Route::post('/cart/items', [CartController::class, 'addItem']);
    Route::put('/cart/items/{item}', [CartController::class, 'updateItem']);
    Route::delete('/cart/items/{item}', [CartController::class, 'destroyItem']);

    // Profile
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::post('/profile', [ProfileController::class, 'update']);

    // Addresses
    Route::get('addresses', [AdressController::class, 'index']);
    Route::post('addresses', [AdressController::class, 'store']);
    Route::put('addresses/{adress}', [AdressController::class, 'update']);
    Route::delete('addresses/{adress}', [AdressController::class, 'destroy']);

    // Reviews
    Route::post('/products/{product}/reviews', [ReviewController::class, 'store']);
    Route::put('/reviews/{review}', [ReviewController::class, 'update']);
    Route::delete('/reviews/{review}', [ReviewController::class, 'destroy']);

    // Favorites
    Route::post('favorites/{product}', [FavoriteController::class, 'toggle']);
    Route::get('favorites', [FavoriteController::class, 'index']);
});

// ───────────── Admin prefix ─────────────
Route::prefix('admin')->middleware(['auth:sanctum', 'admin'])->group(function () {
    Route::get('seller-applications', [AdminSellerApplicationController::class, 'index']);
    Route::patch('seller-applications/{application}', [AdminSellerApplicationController::class, 'decide']);
    Route::get('dashboard', [AdminDashboardController::class, 'summary']);
    Route::get('customers', [AdminCustomerController::class, 'index']);
    Route::get('orders', [AdminOrderController::class, 'apiIndex']);
    Route::get('orders/{order}', [AdminOrderController::class, 'apiShow']);
    Route::patch('orders/{order}/status', [AdminOrderController::class, 'apiUpdateStatus']);
    Route::post('products', [ProductController::class, 'store']);
    Route::put('products/{product}', [ProductController::class, 'update']);
    Route::patch('products/{product}', [ProductController::class, 'update']);
    Route::delete('products/{product}', [ProductController::class, 'destroy']);
    Route::post('categories', [CategoriesController::class, 'store']);
    Route::get('categories', [CategoriesController::class, 'index']);
    Route::put('categories/{categories}', [CategoriesController::class, 'update']);
    Route::delete('categories/{categories}', [CategoriesController::class, 'destroy']);
    Route::post('promotions', [PromotionController::class, 'store']);
});
