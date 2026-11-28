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
 * Sends a newly-registered discount card to its customer — by SMS (a link
 * to their personal barcode page) or by e-mail (the barcode embedded
 * directly, plus the same link).
 */
class DiscountCardDeliveryService
{
    public function __construct(private readonly SmsService $sms) {}

    public function send(DiscountCard $card): void
    {
        $restaurantName = $card->tenant?->name ?? config('app.name');

        if ($card->delivery_channel === DiscountCard::CHANNEL_EMAIL) {
            Notification::route('mail', $card->customer_email)
                ->notifyNow(new DiscountCardIssued($card, $restaurantName));
        } else {
            $this->sms->send($card->customer_phone, $this->smsText($card, $restaurantName));
        }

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

    private function smsText(DiscountCard $card, string $restaurantName): string
    {
        if (str_starts_with((string) $card->tenant?->default_locale, 'ar')) {
            return "مرحباً {$card->customer_name}، تم تفعيل بطاقة الخصم الخاصة بك في {$restaurantName}. "
                ."اعرض هذا الباركود عند الدفع: {$card->card_url}";
        }

        return "Hi {$card->customer_name}, your {$restaurantName} discount card is active. "
            ."Show this barcode when you pay: {$card->card_url}";
    }
}
