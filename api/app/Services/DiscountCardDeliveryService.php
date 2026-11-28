<?php

namespace App\Services;

use App\Models\DiscountCard;
use App\Notifications\DiscountCardIssued;
use BaconQrCode\Renderer\GDLibRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Notification;

/**
 * E-mails a confirmed discount card to its customer (the barcode embedded
 * directly, plus the link), and renders the barcode itself. Text messages
 * go through DiscountCardSmsService.
 */
class DiscountCardDeliveryService
{
    public function sendEmail(DiscountCard $card): void
    {
        $restaurantName = $card->tenant?->name ?? config('app.name');

        Notification::route('mail', $card->customer_email)
            ->notifyNow(new DiscountCardIssued($card, $restaurantName));

        $card->forceFill(['card_sent_at' => now()])->save();
    }

    public static function qrPng(DiscountCard $card, int $size = 360): string
    {
        return (new Writer(new GDLibRenderer($size)))->writeString($card->card_url);
    }

    public static function qrSvg(DiscountCard $card, int $size = 320): string
    {
        $renderer = new ImageRenderer(new RendererStyle($size), new SvgImageBackEnd);

        return (new Writer($renderer))->writeString($card->card_url);
    }
}
