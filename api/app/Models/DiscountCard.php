<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class DiscountCard extends Model
{
    use BelongsToTenant;

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_EMAIL = 'email';

    protected $fillable = [
        'tenant_id', 'card_number', 'customer_name', 'customer_birth_date',
        'customer_phone', 'customer_email', 'discount_percentage',
        'accumulated_balance', 'is_active', 'registered_by_user_id',
        'barcode_token', 'delivery_channel', 'card_sent_at',
    ];

    /** The barcode token is the customer's personal credential — never listed in API output. */
    protected $hidden = ['barcode_token'];

    protected $appends = ['card_url'];

    protected $casts = [
        'customer_birth_date' => 'date',
        'discount_percentage' => 'decimal:2',
        'accumulated_balance' => 'decimal:3',
        'is_active' => 'boolean',
        'card_sent_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (DiscountCard $card) {
            $card->barcode_token ??= Str::random(40);
        });
    }

    public function tenant()
    {
        return $this->belongsTo(Tenant::class);
    }

    public function applications()
    {
        return $this->hasMany(DiscountApplication::class);
    }

    public function registeredBy()
    {
        return $this->belongsTo(User::class, 'registered_by_user_id');
    }

    /** The customer's personal card page — also exactly what the barcode encodes. */
    public function getCardUrlAttribute(): ?string
    {
        return $this->barcode_token ? route('discount-card.show', ['token' => $this->barcode_token]) : null;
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
            ->where(fn ($query) => $query->where('barcode_token', $token)->orWhere('card_number', $code))
            ->first();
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
