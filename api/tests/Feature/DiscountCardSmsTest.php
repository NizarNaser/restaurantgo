<?php

use App\Models\DiscountCard;
use App\Models\DiscountCardSmsLog;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed();
    $this->owner = User::where('email', 'owner@demo.com')->firstOrFail();
    $this->tenant = Tenant::find($this->owner->tenant_id);
    Sanctum::actingAs($this->owner, ['*']);

    config([
        'app.base_url' => 'https://go.example.test',
        'services.sms.twilio_account_sid' => 'AC_test_sid',
        'services.sms.twilio_auth_token' => 'super-secret-token',
        'services.sms.twilio_messaging_service_sid' => 'MG_test_service',
        'services.sms.per_phone_per_hour' => 2,
        'services.sms.per_staff_per_day' => 30,
    ]);
});

function draftCard(object $test, string $phone = '+4915112345678', array $extra = []): int
{
    return $test->postJson('/api/discount-cards', array_merge([
        'customer_phone' => $phone, 'customer_name' => 'Test Customer',
        'delivery_channel' => 'sms', 'discount_percentage' => 5,
    ], $extra))->assertCreated()->json('id');
}

function fakeTwilio(): void
{
    Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM'.str_repeat('a', 32), 'status' => 'queued'], 201)]);
}

it('does not call Twilio in dev mode and logs the message and link instead', function () {
    config(['services.sms.mode' => 'dev']);
    Http::fake();
    Log::spy();

    $id = draftCard($this);
    $this->postJson("/api/discount-cards/{$id}/confirm")->assertOk()->assertJsonPath('delivered', true);

    Http::assertNothingSent();
    $card = DiscountCard::findOrFail($id);
    Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => $message === 'SMS (dev mode, not sent)'
        && $context['to'] === '+4915112345678'
        && str_contains($context['message'], 'https://go.example.test/c/'.$card->barcode_token));

    expect($card->smsLogs()->sole())->mode->toBe('dev')->status->toBe('sent')->provider_message_id->toBeNull();
});

it('defaults to dev mode when SMS_MODE is not set', function () {
    config(['services.sms.mode' => null]);
    Http::fake();

    $this->postJson('/api/discount-cards/'.draftCard($this).'/confirm')->assertOk();

    Http::assertNothingSent();
});

it('sends through the Twilio Messaging Service in live mode', function () {
    config(['services.sms.mode' => 'live']);
    fakeTwilio();

    $id = draftCard($this, '067 123 4567', ['customer_country' => 'UA', 'customer_locale' => 'uk']);
    $this->postJson("/api/discount-cards/{$id}/confirm")->assertOk()->assertJsonPath('delivered', true);

    $card = DiscountCard::findOrFail($id);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/Accounts/AC_test_sid/Messages.json')
        && $request['To'] === '+380671234567'
        && $request['MessagingServiceSid'] === 'MG_test_service'
        && ! isset($request['From'])
        && str_contains($request['Body'], 'ваша картка знижки')
        && str_contains($request['Body'], 'https://go.example.test/c/'.$card->barcode_token));

    expect($card->smsLogs()->sole())->status->toBe('sent')->provider_message_id->toStartWith('SM');
});

it('keeps a Latin-script message within one SMS segment', function () {
    config(['services.sms.mode' => 'live']);
    fakeTwilio();

    $this->postJson('/api/discount-cards/'.draftCard($this, '+4915112345678', ['customer_locale' => 'de']).'/confirm')->assertOk();

    Http::assertSent(fn ($request) => mb_strlen($request['Body']) <= 160 && str_contains($request['Body'], 'Ihre Rabattkarte'));
});

it('never sends while the card is still a draft', function () {
    config(['services.sms.mode' => 'live']);
    fakeTwilio();

    $id = draftCard($this);
    $this->postJson("/api/discount-cards/{$id}/resend")->assertStatus(422);

    Http::assertNothingSent();
    expect(DiscountCardSmsLog::count())->toBe(0);
});

it('sends only once for the same card, even when confirmed twice', function () {
    config(['services.sms.mode' => 'live']);
    fakeTwilio();

    $id = draftCard($this);
    $this->postJson("/api/discount-cards/{$id}/confirm")->assertOk()->assertJsonPath('delivered', true);
    $this->postJson("/api/discount-cards/{$id}/confirm")->assertOk()->assertJsonPath('already_confirmed', true);
    $this->postJson("/api/discount-cards/{$id}/resend")->assertStatus(409)
        ->assertJsonPath('message', 'This card has already been sent to the customer.');

    Http::assertSentCount(1);
    expect(DiscountCardSmsLog::count())->toBe(1);
});

it('logs a failed send, shows the error to staff, and lets them resend', function () {
    config(['services.sms.mode' => 'live']);
    Http::fakeSequence('api.twilio.com/*')
        ->push(['code' => 21211, 'message' => "The 'To' number is not a valid phone number."], 400)
        ->push(['sid' => 'SM'.str_repeat('b', 32)], 201);

    $id = draftCard($this);
    $this->postJson("/api/discount-cards/{$id}/confirm")->assertOk()
        ->assertJsonPath('delivered', false)
        ->assertJsonPath('delivery_error', "Sending the text message failed: Twilio 21211: The 'To' number is not a valid phone number.");

    $failed = DiscountCardSmsLog::sole();
    expect($failed)->status->toBe('failed')->error->toContain('21211');
    expect(DiscountCard::findOrFail($id)->card_sent_at)->toBeNull();

    $this->postJson("/api/discount-cards/{$id}/resend")->assertOk()->assertJsonPath('delivered', true);
    expect(DiscountCardSmsLog::latest('id')->first()->status)->toBe('sent');
});

it('never writes the auth token to the log or the SMS log', function () {
    config(['services.sms.mode' => 'live']);
    Http::fake(['api.twilio.com/*' => Http::response(['code' => 20003, 'message' => 'Authenticate'], 401)]);
    Log::spy();

    $this->postJson('/api/discount-cards/'.draftCard($this).'/confirm')->assertOk()->assertJsonPath('delivered', false);

    expect(DiscountCardSmsLog::sole()->error)->not->toContain('super-secret-token');
    Log::shouldNotHaveReceived('info', [Mockery::on(fn ($m) => str_contains((string) $m, 'super-secret-token')), Mockery::any()]);
});

it('allows at most 2 messages per phone number per hour, across restaurants', function () {
    config(['services.sms.mode' => 'live']);
    Http::fake(['api.twilio.com/*' => Http::response(['code' => 30003, 'message' => 'Unreachable'], 400)]);

    $id = draftCard($this);
    $this->postJson("/api/discount-cards/{$id}/confirm")->assertJsonPath('delivered', false); // attempt 1
    $this->postJson("/api/discount-cards/{$id}/resend")->assertStatus(502);                    // attempt 2
    $this->postJson("/api/discount-cards/{$id}/resend")->assertStatus(429)
        ->assertJsonPath('message', 'At most 2 messages per hour can be sent to this number. Try again later.');

    // The same number registered by another restaurant is still limited.
    $otherTenant = Tenant::create([
        'name' => 'Other Restaurant', 'slug' => 'other-sms', 'subdomain' => 'other-sms',
        'plan_id' => Plan::first()->id, 'status' => 'active',
    ]);
    DiscountCardSmsLog::withoutTenantScope()->update(['tenant_id' => $otherTenant->id]);
    $this->postJson("/api/discount-cards/{$id}/resend")->assertStatus(429);

    Http::assertSentCount(2);

    $this->travel(61)->minutes();
    $this->postJson("/api/discount-cards/{$id}/resend")->assertStatus(502); // limit window has passed
    Http::assertSentCount(3);
});

it('caps how many messages one staff account can send per day', function () {
    config(['services.sms.mode' => 'dev', 'services.sms.per_staff_per_day' => 2]);

    $this->postJson('/api/discount-cards/'.draftCard($this, '+4915111111111').'/confirm')->assertJsonPath('delivered', true);
    $this->postJson('/api/discount-cards/'.draftCard($this, '+4915122222222').'/confirm')->assertJsonPath('delivered', true);
    $third = draftCard($this, '+4915133333333');
    $this->postJson("/api/discount-cards/{$third}/confirm")
        ->assertJsonPath('delivered', false)
        ->assertJsonPath('delivery_error', "You have reached today's limit of 2 text messages.");

    $this->travel(25)->hours();
    $this->postJson("/api/discount-cards/{$third}/resend")->assertOk()->assertJsonPath('delivered', true);
});

it('rejects an invalid phone number when registering', function () {
    $this->postJson('/api/discount-cards', [
        'customer_phone' => '12', 'customer_country' => 'DE', 'customer_name' => 'X',
        'delivery_channel' => 'sms', 'discount_percentage' => 5,
    ])->assertStatus(422)->assertJsonPath('errors.customer_phone.0', 'This is not a valid phone number.');
});

it('keeps old /discount-card/ links working', function () {
    $card = DiscountCard::create([
        'tenant_id' => $this->tenant->id, 'card_number' => 'DC-OLD1', 'customer_name' => 'Old Customer',
        'customer_phone' => '+4915199999999', 'discount_percentage' => 5, 'is_active' => true,
        'barcode_token' => str_repeat('x', 40),
    ]);

    $this->get('/discount-card/'.str_repeat('x', 40))->assertOk()->assertSee('Old Customer');
    expect($card->card_url)->toBe('https://go.example.test/c/'.str_repeat('x', 40));
});
