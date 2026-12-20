<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\BookingController;
use App\Http\Controllers\Api\PaymentController;

// authenticated user route
Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

//Room Management API
Route::apiResource('rooms',RoomController::class);


// ==================================
// BOOKING MANAGEMENT API
// ==================================

Route::get('/bookings', [BookingController::class, 'index']);

Route::get('/bookings/{id}', [BookingController::class, 'show']);

Route::post('/bookings', [BookingController::class, 'store']);

Route::put('/bookings/{id}', [BookingController::class, 'update']);

Route::patch('/bookings/{id}/status', [BookingController::class, 'updateStatus']);

Route::delete('/bookings/{id}', [BookingController::class, 'destroy']);


// ==================================
// PAYMENT MANAGEMENT API
// ==================================

Route::get('/payments', [PaymentController::class, 'index']);

Route::get('/payments/{id}', [PaymentController::class, 'show']);

Route::post('/payments', [PaymentController::class, 'store']);

Route::patch('/payments/{id}/status', [PaymentController::class, 'updateStatus']);
