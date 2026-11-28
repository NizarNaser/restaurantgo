<?php

use App\Models\DiscountCard;
use App\Models\Hall;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Table;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\DiscountCardIssued;
use App\Services\SmsService;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed();
    $this->owner = User::where('email', 'owner@demo.com')->firstOrFail();
    $this->tenant = Tenant::find($this->owner->tenant_id);

    $this->waiter = User::create([
        'tenant_id' => $this->tenant->id, 'name' => 'Waiter One', 'email' => 'waiter-dc@demo.com',
        'password' => bcrypt('password'), 'is_active' => true,
    ]);
    $this->waiter->assignRole('waiter');

    $hall = Hall::create(['tenant_id' => $this->tenant->id, 'name' => 'Main Hall']);
    $this->table = Table::create(['tenant_id' => $this->tenant->id, 'hall_id' => $hall->id, 'table_number' => 'DC1']);

    $category = MenuCategory::create(['tenant_id' => $this->tenant->id, 'sort_order' => 0, 'is_active' => true]);
    $this->item = MenuItem::create([
        'tenant_id' => $this->tenant->id, 'menu_category_id' => $category->id,
        'base_price' => 50.00, 'is_available' => true,
    ]);

    $this->card = DiscountCard::create([
        'tenant_id' => $this->tenant->id, 'card_number' => 'DC-TEST1',
        'customer_name' => 'Card Customer', 'customer_phone' => '+49111111',
        'discount_percentage' => 10, 'accumulated_balance' => 30, 'is_active' => true,
    ]);
});

/** Opens the test table as the waiter with a 100.00 bill, scanning the card onto it. */
function openBillWithCard(object $test, int $quantity = 2): array
{
    Sanctum::actingAs($test->waiter, ['*']);
    $order = $test->postJson("/api/tables/{$test->table->id}/open")->json('order');
    $test->postJson("/api/orders/{$order['id']}/items", [
        'items' => [['menu_item_id' => $test->item->id, 'quantity' => $quantity]],
    ])->assertCreated();

    $test->postJson("/api/orders/{$order['id']}/discount-card", ['code' => $test->card->card_url])
        ->assertOk()
        ->assertJsonPath('discount_card.id', $test->card->id);

    return $order;
}

it('registers a card by phone number and texts the customer their barcode link', function () {
    $sms = $this->mock(SmsService::class);
    $sms->shouldReceive('send')->once()->withArgs(fn ($phone, $message) => $phone === '+49222222' && str_contains($message, '/discount-card/'));

    Sanctum::actingAs($this->owner, ['*']);
    $response = $this->postJson('/api/discount-cards', [
        'customer_phone' => '+49222222', 'customer_name' => 'Lina',
        'delivery_channel' => 'sms', 'discount_percentage' => 5,
    ])->assertCreated()->assertJsonPath('delivered', true)->assertJsonMissingPath('barcode_token');

    $card = DiscountCard::findOrFail($response->json('id'));
    expect($card->card_number)->toStartWith('DC-');
    expect($card->card_sent_at)->not->toBeNull();

    $this->get($card->card_url)->assertOk()->assertSee('Lina')->assertSee('<svg', false);
});

it('e-mails the barcode when the customer chooses e-mail', function () {
    Notification::fake();

    Sanctum::actingAs($this->owner, ['*']);
    $this->postJson('/api/discount-cards', [
        'customer_phone' => '+49333333', 'customer_name' => 'Omar', 'customer_email' => 'omar@example.com',
        'delivery_channel' => 'email', 'discount_percentage' => 5,
    ])->assertCreated()->assertJsonPath('delivered', true);

    Notification::assertSentOnDemand(DiscountCardIssued::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'omar@example.com');
});

it('requires an e-mail address when the customer chooses e-mail, and a unique phone number', function () {
    Sanctum::actingAs($this->owner, ['*']);

    $this->postJson('/api/discount-cards', [
        'customer_phone' => '+49444444', 'customer_name' => 'No Mail',
        'delivery_channel' => 'email', 'discount_percentage' => 5,
    ])->assertStatus(422)->assertJsonValidationErrors('customer_email');

    $this->postJson('/api/discount-cards', [
        'customer_phone' => $this->card->customer_phone, 'customer_name' => 'Duplicate',
        'delivery_channel' => 'sms', 'discount_percentage' => 5,
    ])->assertStatus(422)->assertJsonValidationErrors('customer_phone');
});

it('lets a waiter scan a card but not register one', function () {
    Sanctum::actingAs($this->waiter, ['*']);

    $this->getJson('/api/discount-cards/lookup?code=' . urlencode($this->card->card_url))
        ->assertOk()->assertJsonPath('id', $this->card->id);

    $this->postJson('/api/discount-cards', [
        'customer_phone' => '+49555555', 'customer_name' => 'X', 'delivery_channel' => 'sms', 'discount_percentage' => 5,
    ])->assertForbidden();
});

it('credits the card percentage of the bill to its balance when paid in cash', function () {
    openBillWithCard($this);

    $this->postJson("/api/tables/{$this->table->id}/close", ['payment_method' => 'cash'])
        ->assertOk()
        ->assertJsonPath('discount_card.earned', 10);

    expect((float) $this->card->fresh()->accumulated_balance)->toBe(40.0);
});

it('pays part of the bill from the balance and the rest by bank card', function () {
    $order = openBillWithCard($this);

    $this->postJson("/api/tables/{$this->table->id}/close", ['payment_method' => 'card', 'balance_amount' => 20])
        ->assertOk();

    $order = Order::findOrFail($order['id']);
    expect((float) $order->total)->toBe(80.0);
    expect((float) $order->balance_paid_amount)->toBe(20.0);
    expect($order->payment_method)->toBe('card');
    // 30 - 20 spent + 10% of the 80 actually paid.
    expect((float) $this->card->fresh()->accumulated_balance)->toBe(18.0);
});

it('refuses to pay more than the card balance', function () {
    openBillWithCard($this);

    $this->postJson("/api/tables/{$this->table->id}/close", ['payment_method' => 'cash', 'balance_amount' => 31])
        ->assertStatus(422);

    expect((float) $this->card->fresh()->accumulated_balance)->toBe(30.0);
    expect($this->table->fresh()->isVacant())->toBeFalse();
});

it('requires an owner or manager approval to pay the whole bill from the balance', function () {
    $this->card->update(['accumulated_balance' => 200]);
    $order = openBillWithCard($this);

    $this->postJson("/api/tables/{$this->table->id}/close", ['balance_amount' => 100])->assertForbidden();
    $this->postJson("/api/tables/{$this->table->id}/close", ['balance_amount' => 100, 'password' => 'password'])->assertForbidden();
    expect((float) $this->card->fresh()->accumulated_balance)->toBe(200.0);

    $this->postJson("/api/tables/{$this->table->id}/close", ['balance_amount' => 100, 'access_code' => ownerAccessCode($this)])
        ->assertOk();

    expect((float) Order::findOrFail($order['id'])->total)->toBe(0.0);
    expect((float) $this->card->fresh()->accumulated_balance)->toBe(100.0);
});

function ownerAccessCode(object $test): string
{
    \App\Models\StaffCard::updateOrCreate(
        ['tenant_id' => $test->tenant->id, 'user_id' => $test->owner->id],
        ['card_identifier' => 'OWNER-DC-' . uniqid(), 'access_code' => '9876', 'is_active' => true],
    );

    return '9876';
}

it('renders the e-mail with the barcode embedded', function () {
    $this->card->update(['customer_email' => 'card@example.com', 'delivery_channel' => 'email']);

    app(\App\Services\DiscountCardDeliveryService::class)->send($this->card->fresh()->load('tenant'));

    $sent = collect(app('mailer')->getSymfonyTransport()->messages());
    expect($sent)->toHaveCount(1);
    expect($sent->first()->getOriginalMessage()->getAttachments())->toHaveCount(1);
});
