<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\DiscountCard;
use App\Services\AuditService;
use App\Services\DiscountCardDeliveryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class DiscountCardController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly DiscountCardDeliveryService $delivery,
    ) {}

    public function index(): JsonResponse
    {
        $cards = DiscountCard::where('tenant_id', app('tenant')->id)->orderByDesc('created_at')->get();

        return response()->json($cards);
    }

    /**
     * Registers a card against the customer's phone number, then sends the
     * customer their personal barcode by SMS or e-mail (their choice). The
     * card is kept even if sending fails — staff can re-send it later.
     */
    public function store(Request $request): JsonResponse
    {
        $tenantId = app('tenant')->id;

        $data = $request->validate([
            'customer_phone' => ['required', 'string', 'max:50', Rule::unique('discount_cards')->where('tenant_id', $tenantId)],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_birth_date' => ['nullable', 'date'],
            'customer_email' => ['nullable', 'required_if:delivery_channel,email', 'email', 'max:255'],
            'delivery_channel' => ['required', Rule::in([DiscountCard::CHANNEL_SMS, DiscountCard::CHANNEL_EMAIL])],
            'card_number' => ['nullable', 'string', 'max:100', Rule::unique('discount_cards')->where('tenant_id', $tenantId)],
            'discount_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
        ], [
            'customer_phone.unique' => 'A discount card is already registered for this phone number.',
        ]);

        $card = DiscountCard::create(array_merge($data, [
            'tenant_id' => $tenantId,
            'card_number' => $data['card_number'] ?? $this->generateCardNumber($tenantId),
            'registered_by_user_id' => $request->user()->id,
        ]));

        $this->audit->log('discount_card.created', $card);

        return response()->json(array_merge($card->fresh()->toArray(), $this->sendCard($card)), 201);
    }

    public function resend(DiscountCard $discountCard): JsonResponse
    {
        $this->authorizeTenant($discountCard);

        $result = $this->sendCard($discountCard);
        abort_unless($result['delivered'], 502, $result['delivery_error'] ?? 'Could not send the card.');

        return response()->json(array_merge($discountCard->fresh()->toArray(), $result));
    }

    public function update(Request $request, DiscountCard $discountCard): JsonResponse
    {
        $this->authorizeTenant($discountCard);
        $tenantId = app('tenant')->id;

        $data = $request->validate([
            'customer_name' => ['sometimes', 'string', 'max:255'],
            'customer_birth_date' => ['sometimes', 'nullable', 'date'],
            'customer_phone' => ['sometimes', 'string', 'max:50', Rule::unique('discount_cards')->where('tenant_id', $tenantId)->ignore($discountCard->id)],
            'customer_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'delivery_channel' => ['sometimes', Rule::in([DiscountCard::CHANNEL_SMS, DiscountCard::CHANNEL_EMAIL])],
            'discount_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $discountCard->update($data);
        $this->audit->log('discount_card.updated', $discountCard, $data);

        return response()->json($discountCard);
    }

    public function destroy(DiscountCard $discountCard): JsonResponse
    {
        $this->authorizeTenant($discountCard);

        $this->audit->log('discount_card.deleted', $discountCard);
        $discountCard->delete();

        return response()->json(['message' => 'Discount card deleted.']);
    }

    /**
     * Floor staff scan the customer's barcode (or type the card number /
     * phone number) to find their card and its current balance.
     */
    public function lookup(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required_without:card_number', 'nullable', 'string', 'max:500'], 'card_number' => ['nullable', 'string', 'max:500']]);

        $code = (string) ($request->input('code') ?? $request->input('card_number'));
        $tenantId = app('tenant')->id;

        $card = DiscountCard::findActiveByCode($tenantId, $code)
            ?? DiscountCard::where('tenant_id', $tenantId)->where('is_active', true)->where('customer_phone', trim($code))->first();

        abort_if(! $card, 404, 'No active discount card found for that code.');

        return response()->json($card);
    }

    /**
     * @return array{delivered: bool, delivery_error?: string}
     */
    private function sendCard(DiscountCard $card): array
    {
        if ($card->delivery_channel === DiscountCard::CHANNEL_EMAIL && ! $card->customer_email) {
            return ['delivered' => false, 'delivery_error' => 'This card has no e-mail address to send to.'];
        }

        try {
            $this->delivery->send($card->loadMissing('tenant'));
            $this->audit->log('discount_card.sent', $card, ['channel' => $card->delivery_channel]);

            return ['delivered' => true];
        } catch (Throwable $e) {
            report($e);

            return ['delivered' => false, 'delivery_error' => 'The card was saved, but sending it to the customer failed.'];
        }
    }

    private function generateCardNumber(int $tenantId): string
    {
        do {
            $number = 'DC-'.strtoupper(Str::random(8));
        } while (DiscountCard::where('tenant_id', $tenantId)->where('card_number', $number)->exists());

        return $number;
    }

    private function authorizeTenant(DiscountCard $card): void
    {
        abort_if((int) $card->tenant_id !== (int) app('tenant')->id, 403, 'Forbidden.');
    }
}
