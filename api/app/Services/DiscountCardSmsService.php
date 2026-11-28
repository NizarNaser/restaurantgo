<?php

namespace App\Services;

use App\Exceptions\SmsAlreadySent;
use App\Exceptions\SmsRateLimited;
use App\Exceptions\SmsSendFailed;
use App\Models\DiscountCard;
use App\Models\DiscountCardSmsLog;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Texts a confirmed discount card's link to its customer — once.
 *
 * Every attempt is logged (queued → sent|failed). The log doubles as the
 * rate limiter: at most N texts per phone number per hour (counted across
 * all restaurants, so the same victim number can't be spammed from several
 * accounts) and a daily cap per staff account — both bound the Twilio bill.
 */
class DiscountCardSmsService
{
    /** A "queued" attempt younger than this is treated as still in flight. */
    private const IN_FLIGHT_MINUTES = 5;

    /** Message templates — kept short so Latin-script texts fit one segment. */
    private const TEMPLATES = [
        'en' => ':restaurant: your discount card :url',
        'de' => ':restaurant: Ihre Rabattkarte :url',
        'fr' => ':restaurant : votre carte de réduction :url',
        'ar' => ':restaurant: بطاقة الخصم الخاصة بك :url',
        'uk' => ':restaurant: ваша картка знижки :url',
    ];

    public function __construct(private readonly SmsService $sms) {}

    /** @return array<int, string> */
    public static function supportedLocales(): array
    {
        return array_keys(self::TEMPLATES);
    }

    /**
     * @throws SmsAlreadySent
     * @throws SmsRateLimited
     * @throws SmsSendFailed (after logging the failed attempt)
     */
    public function send(DiscountCard $card, ?User $staff): DiscountCardSmsLog
    {
        $phone = (string) $card->customer_phone;

        try {
            // Serializes sends to one phone number, so two clicks (or two
            // tabs) can't both pass the "already sent" and limit checks.
            return Cache::lock('sms-send:'.$phone, 20)->block(10, fn () => $this->sendLocked($card, $staff, $phone));
        } catch (LockTimeoutException) {
            throw new SmsRateLimited('Another message to this number is being sent. Try again in a moment.');
        }
    }

    public function alreadySent(DiscountCard $card): bool
    {
        return DiscountCardSmsLog::withoutTenantScope()
            ->where('discount_card_id', $card->id)
            ->where(fn ($query) => $query
                ->where('status', DiscountCardSmsLog::STATUS_SENT)
                ->orWhere(fn ($q) => $q->where('status', DiscountCardSmsLog::STATUS_QUEUED)
                    ->where('created_at', '>', now()->subMinutes(self::IN_FLIGHT_MINUTES))))
            ->exists();
    }

    public function messageFor(DiscountCard $card): string
    {
        $locale = Str::before((string) ($card->customer_locale ?: $card->tenant?->default_locale ?: config('app.locale')), '-');
        $template = self::TEMPLATES[$locale] ?? self::TEMPLATES['en'];
        $restaurant = Str::limit((string) ($card->tenant?->name ?? config('app.name')), 30, '');

        return strtr($template, [':restaurant' => $restaurant, ':url' => (string) $card->card_url]);
    }

    private function sendLocked(DiscountCard $card, ?User $staff, string $phone): DiscountCardSmsLog
    {
        if ($this->alreadySent($card)) {
            throw new SmsAlreadySent('This card has already been sent to the customer.');
        }

        $this->enforceLimits($phone, $staff);

        $log = DiscountCardSmsLog::create([
            'tenant_id' => $card->tenant_id,
            'discount_card_id' => $card->id,
            'user_id' => $staff?->id,
            'phone' => $phone,
            'mode' => $this->sms->mode(),
            'status' => DiscountCardSmsLog::STATUS_QUEUED,
        ]);

        try {
            $messageId = $this->sms->sendSms($phone, $this->messageFor($card));
        } catch (SmsSendFailed $e) {
            $log->update(['status' => DiscountCardSmsLog::STATUS_FAILED, 'error' => Str::limit($e->getMessage(), 1000)]);

            throw $e;
        }

        $log->update(['status' => DiscountCardSmsLog::STATUS_SENT, 'provider_message_id' => $messageId]);
        $card->forceFill(['card_sent_at' => now()])->save();

        return $log;
    }

    private function enforceLimits(string $phone, ?User $staff): void
    {
        $perPhone = (int) config('services.sms.per_phone_per_hour', 2);
        $sentToPhone = DiscountCardSmsLog::withoutTenantScope()
            ->where('phone', $phone)
            ->where('created_at', '>', now()->subHour())
            ->count();

        if ($sentToPhone >= $perPhone) {
            throw new SmsRateLimited("At most {$perPhone} messages per hour can be sent to this number. Try again later.");
        }

        if (! $staff) {
            return;
        }

        $perStaff = (int) config('services.sms.per_staff_per_day', 30);
        $sentByStaff = DiscountCardSmsLog::withoutTenantScope()
            ->where('user_id', $staff->id)
            ->where('created_at', '>', now()->subDay())
            ->count();

        if ($sentByStaff >= $perStaff) {
            throw new SmsRateLimited("You have reached today's limit of {$perStaff} text messages.");
        }
    }
}
