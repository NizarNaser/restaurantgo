<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// A customer's personal discount card (barcode + balance) — linked from the
// SMS/e-mail sent at registration, and encoded in the barcode itself.
Route::get('/discount-card/{token}', [\App\Http\Controllers\Public\DiscountCardPageController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{20,64}')
    ->middleware('throttle:60,1')
    ->name('discount-card.show');
