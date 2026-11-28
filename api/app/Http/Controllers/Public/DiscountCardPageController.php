<?php

namespace App\Http\Controllers\Public;

use App\Http\Controllers\Controller;
use App\Models\DiscountCard;
use App\Services\DiscountCardDeliveryService;
use Illuminate\Http\Response;

/**
 * The customer's personal discount-card page — the link sent by SMS/e-mail,
 * and exactly what the card's barcode encodes. The 40-character random
 * token in the URL is the only credential; no tenant is bound here.
 */
class DiscountCardPageController extends Controller
{
    public function show(string $token): Response
    {
        $card = DiscountCard::withoutTenantScope()->with('tenant')->where('barcode_token', $token)->firstOrFail();

        return response()->view('public.discount-card', [
            'card' => $card,
            'svg' => DiscountCardDeliveryService::qrSvg($card),
            'restaurantName' => $card->tenant?->name ?? config('app.name'),
            'isArabic' => str_starts_with((string) $card->tenant?->default_locale, 'ar'),
        ])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex');
    }
}
