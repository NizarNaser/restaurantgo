<?php

namespace App\Notifications;

use App\Models\DiscountCard;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DiscountCardIssued extends Notification
{
    use Queueable;

    public function __construct(
        private readonly DiscountCard $card,
        private readonly string $restaurantName,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $isArabic = str_starts_with((string) $this->card->tenant?->default_locale, 'ar');

        return (new MailMessage)
            ->subject($isArabic ? "بطاقة الخصم الخاصة بك في {$this->restaurantName}" : "Your {$this->restaurantName} discount card")
            ->view('mail.discount-card', [
                'card' => $this->card,
                'restaurantName' => $this->restaurantName,
                'isArabic' => $isArabic,
            ]);
    }
}
