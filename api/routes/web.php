<?php

use App\Http\Controllers\Public\DiscountCardPageController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// A customer's personal discount card (barcode + balance) — the link texted
// at registration (`APP_BASE_URL/c/<token>`), and encoded in the barcode.
// /discount-card/<token> is the original form, kept so links already sent
// keep working.
Route::get('/c/{token}', [DiscountCardPageController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]{20,64}')
    ->middleware('throttle:60,1')
    ->name('discount-card.show');
Route::get('/discount-card/{token}', [DiscountCardPageController::class, 'show'])
    ->where('token', '[A-Za-z0-9_-]{20,64}')
    ->middleware('throttle:60,1')
    ->name('discount-card.show-legacy');
