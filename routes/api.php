<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CategoriesController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\AdressController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\OrderController;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// ───────────── Public ─────────────
Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/reset-password', [AuthController::class, 'resetPassword']);

Route::post('categories', [CategoriesController::class, 'store']);
Route::get('promotions', [PromotionController::class, 'index']);
Route::post('products', [ProductController::class, 'store']);
Route::get('products', [ProductController::class, 'index']);
Route::get('/products/{product}/reviews', [ReviewController::class, 'index']);

// ───────────── Logged-in users ─────────────
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    // Orders
    Route::get('/orders', [OrderController::class, 'index']);
    Route::post('/orders', [OrderController::class, 'store']);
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
Route::prefix('admin')->middleware('auth:sanctum')->group(function () {
    Route::get('categories', [CategoriesController::class, 'index']);
    Route::put('categories/{categories}', [CategoriesController::class, 'update']);
    Route::delete('categories/{categories}', [CategoriesController::class, 'destroy']);
    Route::post('promotions', [PromotionController::class, 'store']);
});