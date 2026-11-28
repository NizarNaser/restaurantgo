<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Services\Currency;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DiscountCard extends Model
{
    use BelongsToTenant;

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_EMAIL = 'email';

    /** The card's percentage of each bill is credited to its balance. */
    public const TYPE_BONUS = 'bonus';

    /** The card's percentage is taken straight off the bill — no balance. */
    public const TYPE_DIRECT = 'direct';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_CONFIRMED = 'confirmed';

    protected $fillable = [
        'tenant_id', 'card_number', 'customer_name', 'customer_birth_date',
        'customer_phone', 'customer_email', 'discount_percentage',
        'accumulated_balance', 'is_active', 'registered_by_user_id',
        'barcode_token', 'delivery_channel', 'card_sent_at',
        'status', 'card_type', 'confirmed_at', 'customer_country', 'customer_locale',
    ];

    /**
     * The barcode token is the customer's personal credential — never listed
     * in API output. card_url (which contains it) is not appended by default
     * either: only the admin card-management endpoints add it, so floor staff
     * who scan a card never receive a link to open its barcode themselves.
     */
    protected $hidden = ['barcode_token'];

    protected $casts = [
        'customer_birth_date' => 'date',
        'discount_percentage' => 'decimal:2',
        'accumulated_balance' => 'decimal:3',
        'is_active' => 'boolean',
        'card_sent_at' => 'datetime',
        'confirmed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (DiscountCard $card) {
            $card->barcode_token ??= self::generateToken();
        });
    }

    /**
     * The card's link credential: 32 bytes from the CSPRNG, base64url
     * encoded (43 characters, no padding). Never derived from the id.
     */
    public static function generateToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public function isDirect(): bool
    {
        return $this->card_type === self::TYPE_DIRECT;
    }

    public function isConfirmed(): bool
    {
        return $this->status !== self::STATUS_DRAFT;
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function applications()
    {
        return $this->hasMany(DiscountApplication::class);
    }

    public function smsLogs()
    {
        return $this->hasMany(DiscountCardSmsLog::class);
    }

    public function latestSmsLog()
    {
        return $this->hasOne(DiscountCardSmsLog::class)->latestOfMany();
    }

    public function registeredBy()
    {
        return $this->belongsTo(User::class, 'registered_by_user_id');
    }

    /**
     * The customer's personal card page (`APP_BASE_URL/c/<token>`) — the
     * link texted to them, and exactly what the barcode encodes.
     */
    public function getCardUrlAttribute(): ?string
    {
        return $this->barcode_token ? rtrim((string) config('app.base_url'), '/').'/c/'.$this->barcode_token : null;
    }

    /**
     * Finds a tenant's active card from whatever a scanner (or a person)
     * produced: the full card URL the barcode encodes, the bare token, or
     * the printed card number.
     */
    public static function findActiveByCode(int $tenantId, string $code): ?self
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        $token = str_contains($code, '/') ? Str::afterLast(rtrim($code, '/'), '/') : $code;

        return self::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('status', '!=', self::STATUS_DRAFT)
            ->where(fn ($query) => $query->where('barcode_token', $token)->orWhere('card_number', $code))
            ->first();
    }

    /**
     * What floor staff scan or type onto a bill: the barcode/link, the card
     * number, or the customer's phone number (in any common format — read in
     * the restaurant's country when it has no country code).
     */
    public static function findActiveForScan(int $tenantId, string $code): ?self
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        $card = self::findActiveByCode($tenantId, $code);
        if ($card) {
            return $card;
        }

        $phones = array_values(array_unique(array_filter([$code, PhoneNumber::tryE164($code, self::defaultCountryFor($tenantId))])));

        return self::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where('status', '!=', self::STATUS_DRAFT)
            ->whereIn('customer_phone', $phones)
            ->first();
    }

    /** The restaurant's country (its first branch that has one) — for reading local phone numbers. */
    public static function defaultCountryFor(int $tenantId): ?string
    {
        $country = Branch::where('tenant_id', $tenantId)->whereNotNull('country')->orderBy('id')->value('country');

        return $country ? strtoupper($country) : null;
    }

    /**
     * The discount a direct card will take off this still-open order when
     * it is paid (DiscountCardSettlementService applies it then) — so the
     * bill can show it beforehand. 0 once it has been applied.
     */
    public static function pendingDirectDiscount(Order $order): float
    {
        if (! $order->discount_card_id || in_array($order->status, ['completed', 'cancelled'], true)) {
            return 0.0;
        }

        $card = $order->relationLoaded('discountCard') ? $order->discountCard : $order->discountCard()->first();
        if (! $card || ! $card->is_active || ! $card->isDirect()) {
            return 0.0;
        }

        $total = (float) $order->total;

        return min($total, Currency::round($total * ((float) $card->discount_percentage) / 100, $order->currency));
    }

    public function accumulate(float $amount): void
    {
        $this->increment('accumulated_balance', $amount);
    }

    public function redeem(float $amount): void
    {
        $this->decrement('accumulated_balance', $amount);
    }
}
