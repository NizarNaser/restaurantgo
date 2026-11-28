<?php

namespace App\Http\Controllers\Tenant;

use App\Exceptions\SmsAlreadySent;
use App\Exceptions\SmsRateLimited;
use App\Exceptions\SmsSendFailed;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\DiscountCard;
use App\Models\User;
use App\Services\AuditService;
use App\Services\DiscountCardDeliveryService;
use App\Services\DiscountCardSmsService;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class DiscountCardController extends Controller
{
    public function __construct(
        private readonly AuditService $audit,
        private readonly DiscountCardDeliveryService $delivery,
        private readonly DiscountCardSmsService $sms,
    ) {}

    public function index(): JsonResponse
    {
        $cards = DiscountCard::where('tenant_id', app('tenant')->id)
            ->with('latestSmsLog')
            ->orderByDesc('created_at')
            ->get()
            ->append('card_url');

        return response()->json($cards);
    }

    /** What the registration form needs: the default phone country and the message languages. */
    public function options(): JsonResponse
    {
        return response()->json([
            'default_country' => $this->defaultCountry(),
            'locales' => DiscountCardSmsService::supportedLocales(),
            'default_locale' => Str::before((string) app('tenant')->default_locale, '-') ?: config('app.locale'),
        ]);
    }

    /**
     * Registers a card as a draft. Nothing is sent to the customer until
     * staff confirm it (confirm()).
     */
    public function store(Request $request): JsonResponse
    {
        $tenantId = app('tenant')->id;

        $data = $request->validate([
            'customer_phone' => ['required', 'string', 'max:50'],
            'customer_country' => ['nullable', 'string', 'size:2', 'alpha'],
            'customer_name' => ['required', 'string', 'max:255'],
            'customer_birth_date' => ['nullable', 'date'],
            'customer_email' => ['nullable', 'required_if:delivery_channel,email', 'email', 'max:255'],
            'customer_locale' => ['nullable', Rule::in(DiscountCardSmsService::supportedLocales())],
            'delivery_channel' => ['required', Rule::in([DiscountCard::CHANNEL_SMS, DiscountCard::CHANNEL_EMAIL])],
            'card_type' => ['nullable', Rule::in([DiscountCard::TYPE_BONUS, DiscountCard::TYPE_DIRECT])],
            'card_number' => ['nullable', 'string', 'max:100', Rule::unique('discount_cards')->where('tenant_id', $tenantId)],
            'discount_percentage' => ['required', 'numeric', 'min:0', 'max:100'],
        ]);

        $data['customer_country'] = strtoupper($data['customer_country'] ?? '') ?: $this->defaultCountry();
        $data['customer_phone'] = $this->normalizePhone($data['customer_phone'], $data['customer_country']);

        $card = DiscountCard::create(array_merge($data, [
            'tenant_id' => $tenantId,
            'status' => DiscountCard::STATUS_DRAFT,
            'card_type' => $data['card_type'] ?? DiscountCard::TYPE_BONUS,
            'card_number' => $data['card_number'] ?? $this->generateCardNumber($tenantId),
            'registered_by_user_id' => $request->user()->id,
        ]));

        $this->audit->log('discount_card.created', $card);

        return response()->json($card->fresh()->append('card_url'), 201);
    }

    /**
     * Staff confirm a draft card — the only step that sends the customer
     * their link. Confirming twice (double click, retry) sends nothing new.
     */
    public function confirm(Request $request, DiscountCard $discountCard): JsonResponse
    {
        $this->authorizeTenant($discountCard);

        // Atomic draft → confirmed transition: only the request that flips
        // the row goes on to send.
        $confirmed = DiscountCard::whereKey($discountCard->id)
            ->where('status', DiscountCard::STATUS_DRAFT)
            ->update(['status' => DiscountCard::STATUS_CONFIRMED, 'confirmed_at' => now()]);

        $card = $discountCard->fresh()->append('card_url');

        if (! $confirmed) {
            return response()->json(array_merge($card->load('latestSmsLog')->toArray(), ['already_confirmed' => true]));
        }

        $this->audit->log('discount_card.confirmed', $card);

        return response()->json(array_merge($card->toArray(), $this->sendCard($card, $request->user())));
    }

    /** Re-sends after a failed attempt — still bound by the SMS rate limits. */
    public function resend(Request $request, DiscountCard $discountCard): JsonResponse
    {
        $this->authorizeTenant($discountCard);
        abort_unless($discountCard->isConfirmed(), 422, 'Confirm the card before sending it.');

        $result = $this->sendCard($discountCard, $request->user());
        abort_unless($result['delivered'], $result['status'] ?? 502, $result['delivery_error'] ?? 'Could not send the card.');

        return response()->json(array_merge($discountCard->fresh()->append('card_url')->toArray(), $result));
    }

    public function update(Request $request, DiscountCard $discountCard): JsonResponse
    {
        $this->authorizeTenant($discountCard);

        $data = $request->validate([
            'customer_name' => ['sometimes', 'string', 'max:255'],
            'customer_birth_date' => ['sometimes', 'nullable', 'date'],
            'customer_phone' => ['sometimes', 'string', 'max:50'],
            'customer_country' => ['sometimes', 'nullable', 'string', 'size:2', 'alpha'],
            'customer_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'customer_locale' => ['sometimes', 'nullable', Rule::in(DiscountCardSmsService::supportedLocales())],
            'delivery_channel' => ['sometimes', Rule::in([DiscountCard::CHANNEL_SMS, DiscountCard::CHANNEL_EMAIL])],
            'discount_percentage' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'card_type' => ['sometimes', Rule::in([DiscountCard::TYPE_BONUS, DiscountCard::TYPE_DIRECT])],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('customer_country', $data)) {
            $data['customer_country'] = strtoupper((string) $data['customer_country']) ?: null;
        }
        if (isset($data['customer_phone'])) {
            $country = $data['customer_country'] ?? $discountCard->customer_country ?? $this->defaultCountry();
            $data['customer_phone'] = $this->normalizePhone($data['customer_phone'], $country, $discountCard->id);
        }

        $discountCard->update($data);
        $this->audit->log('discount_card.updated', $discountCard, $data);

        return response()->json($discountCard->append('card_url'));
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

        $code = trim((string) ($request->input('code') ?? $request->input('card_number')));
        $tenantId = app('tenant')->id;
        $phones = array_values(array_unique(array_filter([$code, PhoneNumber::tryE164($code, $this->defaultCountry())])));

        $card = DiscountCard::findActiveByCode($tenantId, $code)
            ?? DiscountCard::where('tenant_id', $tenantId)->where('is_active', true)
                ->where('status', '!=', DiscountCard::STATUS_DRAFT)
                ->whereIn('customer_phone', $phones)->first();

        abort_if(! $card, 404, 'No active discount card found for that code.');

        return response()->json($card);
    }

    /**
     * @return array{delivered: bool, delivery_error?: string, status?: int}
     */
    private function sendCard(DiscountCard $card, ?User $staff): array
    {
        $card->loadMissing('tenant');

        if ($card->delivery_channel === DiscountCard::CHANNEL_EMAIL) {
            if (! $card->customer_email) {
                return ['delivered' => false, 'delivery_error' => 'This card has no e-mail address to send to.', 'status' => 422];
            }

            try {
                $this->delivery->sendEmail($card);
            } catch (Throwable $e) {
                report($e);

                return ['delivered' => false, 'delivery_error' => 'The card was saved, but e-mailing it to the customer failed.'];
            }
        } else {
            try {
                $this->sms->send($card, $staff);
            } catch (SmsAlreadySent $e) {
                return ['delivered' => false, 'delivery_error' => $e->getMessage(), 'status' => 409];
            } catch (SmsRateLimited $e) {
                return ['delivered' => false, 'delivery_error' => $e->getMessage(), 'status' => 429];
            } catch (SmsSendFailed $e) {
                return ['delivered' => false, 'delivery_error' => 'Sending the text message failed: '.$e->getMessage()];
            }
        }

        $this->audit->log('discount_card.sent', $card, ['channel' => $card->delivery_channel ?? DiscountCard::CHANNEL_SMS]);

        return ['delivered' => true];
    }

    /**
     * @throws ValidationException when the number is invalid or already registered
     */
    private function normalizePhone(string $input, ?string $country, ?int $ignoreCardId = null): string
    {
        try {
            $phone = PhoneNumber::toE164($input, $country);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['customer_phone' => $e->getMessage()]);
        }

        $taken = DiscountCard::where('tenant_id', app('tenant')->id)
            ->where('customer_phone', $phone)
            ->when($ignoreCardId, fn ($query) => $query->whereKeyNot($ignoreCardId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['customer_phone' => 'A discount card is already registered for this phone number.']);
        }

        return $phone;
    }

    /** The country of the restaurant's first branch that has one set. */
    private function defaultCountry(): ?string
    {
        $country = Branch::where('tenant_id', app('tenant')->id)->whereNotNull('country')->orderBy('id')->value('country');

        return $country ? strtoupper($country) : null;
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
