<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\DiscountCard;
use App\Models\Order;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Scanning a customer's discount card onto an open table order. Floor
 * staff (waiter, bartender, admin) scan the card's barcode; nothing is
 * credited or spent yet. When the bill is paid (TableController::close),
 * the card's percentage is credited to its balance, and the customer can
 * choose to settle part of the bill from that balance — see
 * DiscountCardSettlementService.
 */
class DiscountApplicationController extends Controller
{
    public function __construct(private readonly AuditService $audit) {}

    public function attach(Request $request, Order $order): JsonResponse
    {
        $this->authorizeTenantOrder($order);
        abort_if(in_array($order->status, ['completed', 'cancelled']), 422, 'This order is already closed.');

        $data = $request->validate(['code' => ['required', 'string', 'max:500']]);

        $card = DiscountCard::findActiveForScan(app('tenant')->id, $data['code']);
        abort_if(! $card, 404, 'No active discount card found for that code.');

        $order->update(['discount_card_id' => $card->id]);
        $order->setRelation('discountCard', $card);
        $this->audit->log('discount_card.attached', $order, ['discount_card_id' => $card->id]);

        return response()->json([
            'order_id' => $order->id,
            'discount_card' => $card,
            'pending_discount' => DiscountCard::pendingDirectDiscount($order),
        ]);
    }

    public function detach(Order $order): JsonResponse
    {
        $this->authorizeTenantOrder($order);
        abort_if(in_array($order->status, ['completed', 'cancelled']), 422, 'This order is already closed.');

        $order->update(['discount_card_id' => null]);
        $this->audit->log('discount_card.detached', $order);

        return response()->json(['order_id' => $order->id, 'discount_card' => null]);
    }

    private function authorizeTenantOrder(Order $order): void
    {
        abort_if((int) $order->tenant_id !== (int) app('tenant')->id, 403, 'Forbidden.');
    }
}
