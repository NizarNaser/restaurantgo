<?php

use App\Models\DiscountCard;
use App\Models\Hall;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\StaffCard;
use App\Models\Table;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\DiscountCardIssued;
use App\Services\DiscountCardDeliveryService;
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

it('registers a card as a draft and texts the barcode link only once staff confirm it', function () {
    $sms = $this->mock(SmsService::class);
    $sms->shouldReceive('mode')->andReturn('live');
    $sms->shouldReceive('sendSms')->once()
        ->withArgs(fn ($phone, $message) => $phone === '+4915112345678' && str_contains($message, '/c/'))
        ->andReturn('SM123');

    Sanctum::actingAs($this->owner, ['*']);
    $response = $this->postJson('/api/discount-cards', [
        'customer_phone' => '0151 1234 5678', 'customer_country' => 'DE', 'customer_name' => 'Lina',
        'delivery_channel' => 'sms', 'discount_percentage' => 5,
    ])->assertCreated()->assertJsonPath('status', 'draft')->assertJsonPath('customer_phone', '+4915112345678')
        ->assertJsonMissingPath('barcode_token');

    $card = DiscountCard::findOrFail($response->json('id'));
    expect($card->card_number)->toStartWith('DC-');
    expect($card->card_sent_at)->toBeNull();
    $this->get($card->card_url)->assertNotFound();

    $this->postJson("/api/discount-cards/{$card->id}/confirm")->assertOk()->assertJsonPath('delivered', true);

    $card->refresh();
    expect($card->status)->toBe('confirmed');
    expect($card->card_sent_at)->not->toBeNull();
    expect($card->smsLogs()->first())->status->toBe('sent')->provider_message_id->toBe('SM123');

    $this->get($card->card_url)->assertOk()->assertSee('Lina')->assertSee('<svg', false);
});

it('e-mails the barcode when the customer chooses e-mail', function () {
    Notification::fake();

    Sanctum::actingAs($this->owner, ['*']);
    $id = $this->postJson('/api/discount-cards', [
        'customer_phone' => '+4915133333333', 'customer_name' => 'Omar', 'customer_email' => 'omar@example.com',
        'delivery_channel' => 'email', 'discount_percentage' => 5,
    ])->assertCreated()->json('id');

    Notification::assertNothingSent();
    $this->postJson("/api/discount-cards/{$id}/confirm")->assertOk()->assertJsonPath('delivered', true);

    Notification::assertSentOnDemand(DiscountCardIssued::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'omar@example.com');
});

it('requires an e-mail address when the customer chooses e-mail, and a unique phone number', function () {
    Sanctum::actingAs($this->owner, ['*']);

    $this->postJson('/api/discount-cards', [
        'customer_phone' => '+4915144444444', 'customer_name' => 'No Mail',
        'delivery_channel' => 'email', 'discount_percentage' => 5,
    ])->assertStatus(422)->assertJsonValidationErrors('customer_email');

    $this->postJson('/api/discount-cards', [
        'customer_phone' => '+4915155555555', 'customer_name' => 'First',
        'delivery_channel' => 'sms', 'discount_percentage' => 5,
    ])->assertCreated();

    $this->postJson('/api/discount-cards', [
        'customer_phone' => '0151 5555 5555', 'customer_country' => 'DE', 'customer_name' => 'Duplicate',
        'delivery_channel' => 'sms', 'discount_percentage' => 5,
    ])->assertStatus(422)->assertJsonValidationErrors('customer_phone');
});

it('lets a waiter scan a card but not register one', function () {
    Sanctum::actingAs($this->waiter, ['*']);

    $this->getJson('/api/discount-cards/lookup?code='.urlencode($this->card->card_url))
        ->assertOk()->assertJsonPath('id', $this->card->id);

    $this->postJson('/api/discount-cards', [
        'customer_phone' => '+4915166666666', 'customer_name' => 'X', 'delivery_channel' => 'sms', 'discount_percentage' => 5,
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
    StaffCard::updateOrCreate(
        ['tenant_id' => $test->tenant->id, 'user_id' => $test->owner->id],
        ['card_identifier' => 'OWNER-DC-'.uniqid(), 'access_code' => '9876', 'is_active' => true],
    );

    return '9876';
}

it('renders the e-mail with the barcode embedded', function () {
    $this->card->update(['customer_email' => 'card@example.com', 'delivery_channel' => 'email']);

    app(DiscountCardDeliveryService::class)->sendEmail($this->card->fresh()->load('tenant'));

    $sent = collect(app('mailer')->getSymfonyTransport()->messages());
    expect($sent)->toHaveCount(1);
    expect($sent->first()->getOriginalMessage()->getAttachments())->toHaveCount(1);
});

it('never gives floor staff a link to open a card barcode themselves', function () {
    $order = openBillWithCard($this);

    $this->getJson('/api/discount-cards/lookup?code='.urlencode($this->card->card_url))
        ->assertOk()->assertJsonMissingPath('card_url')->assertJsonMissingPath('barcode_token');
    $this->getJson("/api/tables/{$this->table->id}/order")
        ->assertOk()->assertJsonPath('order.discount_card.id', $this->card->id)
        ->assertJsonMissingPath('order.discount_card.card_url');
    $this->getJson('/api/discount-cards')->assertForbidden();

    Sanctum::actingAs($this->owner, ['*']);
    $this->getJson('/api/discount-cards')->assertOk()->assertJsonPath('0.card_url', $this->card->card_url);
});

it('takes a direct card percentage straight off the bill without touching any balance', function () {
    $this->card->update(['card_type' => DiscountCard::TYPE_DIRECT, 'discount_percentage' => 15, 'accumulated_balance' => 0]);
    $order = openBillWithCard($this);

    $this->postJson("/api/tables/{$this->table->id}/close", ['payment_method' => 'cash'])
        ->assertOk()
        ->assertJsonPath('discount_card.type', 'direct')
        ->assertJsonPath('discount_card.discounted', 15)
        ->assertJsonPath('discount_card.earned', 0);

    $order = Order::findOrFail($order['id']);
    expect((float) $order->discount_amount)->toBe(15.0);
    expect((float) $order->total)->toBe(85.0);
    expect((float) $this->card->fresh()->accumulated_balance)->toBe(0.0);
});

it('refuses to pay from the balance of a direct card', function () {
    $this->card->update(['card_type' => DiscountCard::TYPE_DIRECT]);
    openBillWithCard($this);

    $this->postJson("/api/tables/{$this->table->id}/close", ['payment_method' => 'cash', 'balance_amount' => 5])
        ->assertStatus(422);
    expect($this->table->fresh()->isVacant())->toBeFalse();
});

it('registers a direct-discount card', function () {
    Sanctum::actingAs($this->owner, ['*']);

    $this->postJson('/api/discount-cards', [
        'customer_phone' => '+4915177777777', 'customer_name' => 'Direct', 'card_type' => 'direct',
        'delivery_channel' => 'sms', 'discount_percentage' => 10,
    ])->assertCreated()->assertJsonPath('card_type', 'direct');

    $this->postJson('/api/discount-cards', [
        'customer_phone' => '+4915188888888', 'customer_name' => 'Default',
        'delivery_channel' => 'sms', 'discount_percentage' => 10,
    ])->assertCreated()->assertJsonPath('card_type', 'bonus');
});

it('finds a card on the table bill by the customer phone number, in any common format', function () {
    \App\Models\Branch::where('tenant_id', $this->tenant->id)->update(['country' => 'DE']);
    $this->card->update(['customer_phone' => '+4915112345678']);
    Sanctum::actingAs($this->waiter, ['*']);
    $order = $this->postJson("/api/tables/{$this->table->id}/open")->json('order');

    foreach (['0151 1234 5678', '+49 151 12345678', '+4915112345678'] as $typed) {
        $this->postJson("/api/orders/{$order['id']}/discount-card", ['code' => $typed])
            ->assertOk()->assertJsonPath('discount_card.id', $this->card->id);
    }
    $this->postJson("/api/orders/{$order['id']}/discount-card", ['code' => '0151 0000 0000'])->assertNotFound();
});

it('shows a direct card discount on the bill before payment, and applies it only once', function () {
    $this->tenant->update(['tax_rate' => 10]);
    $this->card->update(['card_type' => DiscountCard::TYPE_DIRECT, 'discount_percentage' => 20]);
    $order = openBillWithCard($this);

    $this->getJson("/api/orders/{$order['id']}/invoice")
        ->assertOk()
        ->assertJsonPath('order.subtotal', '100.000')
        ->assertJsonPath('order.discount_amount', '20.000')
        ->assertJsonPath('order.total', '80.000')
        ->assertJsonPath('order.tax_amount', 8)
        ->assertJsonPath('order.grand_total', 88);
    expect(Order::findOrFail($order['id'])->total)->toEqual('100.000'); // not applied yet

    $this->postJson("/api/tables/{$this->table->id}/close", ['payment_method' => 'cash'])->assertOk();

    $this->getJson("/api/orders/{$order['id']}/invoice")
        ->assertOk()
        ->assertJsonPath('order.discount_amount', '20.000')
        ->assertJsonPath('order.total', '80.000')
        ->assertJsonPath('order.grand_total', 88);
});
