<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One attempt to text a discount card's link to its customer. */
class DiscountCardSmsLog extends Model
{
    use BelongsToTenant;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id', 'discount_card_id', 'user_id', 'phone', 'mode',
        'status', 'provider_message_id', 'error',
    ];

    public function card()
    {
        return $this->belongsTo(DiscountCard::class, 'discount_card_id');
    }
}
