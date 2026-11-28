<?php

namespace App\Services;

use App\Models\DiscountApplication;
use App\Models\DiscountCard;
use App\Models\Order;
use Illuminate\Http\Request;

/**
 * Settles a discount card when a table's bill is paid.
 *
 * A "direct" card simply takes its percentage off the bill — no balance is
 * earned or spent. A "bonus" card:
 *
 *  1. The customer chooses how much of the bill to pay from the card's
 *     balance; the rest is paid in cash or by bank card. Paying the WHOLE
 *     bill from the balance needs an owner/manager's approval (their
 *     password, or their access code on a shared terminal).
 *  2. The card's percentage of what was actually paid (cash/bank card
 *     part) is then credited to the card's balance for next time.
 *
 * Must run inside the caller's DB transaction (the card row is locked).
 */
class DiscountCardSettlementService
{
    public function __construct(private readonly StaffAccessService $staffAccess) {}

    /**
     * @return array{type: string|null, discounted: float, redeemed: float, earned: float}
     */
    public function settle(Order $order, float $balanceAmount, Request $request): array
    {
        $card = DiscountCard::whereKey($order->discount_card_id)->lockForUpdate()->first();
        if (! $card || ! $card->is_active) {
            abort_if($balanceAmount > 0, 422, 'This order has no active discount card to pay from.');

            return ['type' => null, 'discounted' => 0.0, 'redeemed' => 0.0, 'earned' => 0.0];
        }

        if ($card->isDirect()) {
            abort_if($balanceAmount > 0, 422, 'This card gives a direct discount and has no balance to pay from.');

            return ['type' => DiscountCard::TYPE_DIRECT, 'discounted' => $this->applyDirect($order, $card, $request), 'redeemed' => 0.0, 'earned' => 0.0];
        }

        $currency = $order->currency;
        $orderTotal = (float) $order->total;
        $balanceAmount = Currency::round($balanceAmount, $currency);

        abort_if($balanceAmount < 0, 422, 'The amount paid from the card balance cannot be negative.');
        abort_if($balanceAmount > (float) $card->accumulated_balance, 422, "The card's balance is lower than that amount.");
        abort_if($balanceAmount > $orderTotal, 422, 'The amount paid from the card balance cannot exceed the bill.');

        $approver = null;
        if ($balanceAmount > 0 && $balanceAmount >= $orderTotal) {
            $approver = $this->staffAccess->resolveApprover($request);
            abort_unless(
                $approver && $approver->hasRole(['owner', 'manager']),
                403,
                'Paying the whole bill from the card balance requires an owner or manager approval.'
            );
        }

        $actor = $request->user();

        if ($balanceAmount > 0) {
            $card->redeem($balanceAmount);
            $order->update([
                'discount_amount' => (float) $order->discount_amount + $balanceAmount,
                'total' => Currency::round($orderTotal - $balanceAmount, $currency),
                'balance_paid_amount' => $balanceAmount,
            ]);

            DiscountApplication::create([
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'discount_card_id' => $card->id,
                'requested_by_user_id' => $actor?->id,
                'mode' => DiscountApplication::MODE_REDEEM,
                'amount' => $balanceAmount,
                'status' => DiscountApplication::STATUS_APPROVED,
                'approved_by_user_id' => ($approver ?? $actor)?->id,
                'approved_at' => now(),
            ]);
        }

        $paidAmount = Currency::round($orderTotal - $balanceAmount, $currency);
        $earned = Currency::round($paidAmount * ((float) $card->discount_percentage) / 100, $currency);

        if ($earned > 0) {
            $card->accumulate($earned);

            DiscountApplication::create([
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'discount_card_id' => $card->id,
                'requested_by_user_id' => $actor?->id,
                'mode' => DiscountApplication::MODE_ACCUMULATE,
                'discount_percentage' => $card->discount_percentage,
                'amount' => $earned,
                'status' => DiscountApplication::STATUS_APPROVED,
                'approved_by_user_id' => $actor?->id,
                'approved_at' => now(),
            ]);
        }

        return ['type' => DiscountCard::TYPE_BONUS, 'discounted' => 0.0, 'redeemed' => $balanceAmount, 'earned' => $earned];
    }

    /** Takes the card's percentage off the bill (before tax/service charge, like any discount). */
    private function applyDirect(Order $order, DiscountCard $card, Request $request): float
    {
        $currency = $order->currency;
        $orderTotal = (float) $order->total;
        $discount = min($orderTotal, Currency::round($orderTotal * ((float) $card->discount_percentage) / 100, $currency));

        if ($discount <= 0) {
            return 0.0;
        }

        $order->update([
            'discount_amount' => (float) $order->discount_amount + $discount,
            'total' => Currency::round($orderTotal - $discount, $currency),
        ]);

        DiscountApplication::create([
            'tenant_id' => $order->tenant_id,
            'order_id' => $order->id,
            'discount_card_id' => $card->id,
            'requested_by_user_id' => $request->user()?->id,
            'mode' => DiscountApplication::MODE_DEDUCT,
            'discount_percentage' => $card->discount_percentage,
            'amount' => $discount,
            'status' => DiscountApplication::STATUS_APPROVED,
            'approved_by_user_id' => $request->user()?->id,
            'approved_at' => now(),
        ]);

        return $discount;
    }
}
