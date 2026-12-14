<?php

use App\Models\AuditLog;
use App\Models\Hall;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Table;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    $this->seed();
    $this->owner = User::where('email', 'owner@demo.com')->firstOrFail();
    $this->tenant = Tenant::find($this->owner->tenant_id);
    $this->category = MenuCategory::create(['tenant_id' => $this->tenant->id, 'sort_order' => 0, 'is_active' => true]);
    $this->item = MenuItem::create(['tenant_id' => $this->tenant->id, 'menu_category_id' => $this->category->id, 'base_price' => 10, 'is_available' => true]);
    $hall = Hall::create(['tenant_id' => $this->tenant->id, 'name' => 'Main Hall']);
    $this->table = Table::create(['tenant_id' => $this->tenant->id, 'hall_id' => $hall->id, 'table_number' => '1']);

    $this->otherTenant = Tenant::create([
        'name' => 'Other Restaurant', 'slug' => 'other-restaurant', 'subdomain' => 'other-restaurant',
        'plan_id' => $this->tenant->plan_id, 'status' => 'active', 'default_locale' => 'en',
    ]);
});

/** Opens the table, orders $quantity of the item, and closes it as a paid cash sale. */
function sellAtTable(object $test, int $quantity = 1): array
{
    $order = $test->postJson("/api/tables/{$test->table->id}/open")->json('order');
    $test->postJson("/api/orders/{$order['id']}/items", ['items' => [['menu_item_id' => $test->item->id, 'quantity' => $quantity]]])->assertCreated();
    $test->postJson("/api/tables/{$test->table->id}/close", ['payment_method' => 'cash'])->assertOk();

    return $order;
}

describe('menu prices', function () {
    it('rejects a negative price when creating a menu item', function () {
        Sanctum::actingAs($this->owner, ['*']);

        $this->postJson('/api/menu/items', [
            'menu_category_id' => $this->category->id,
            'translations' => [['locale' => 'en', 'name' => 'Refund trick']],
            'prices' => [['currency' => 'USD', 'price' => -5]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['prices.0.price']);

        expect(MenuItem::count())->toBe(1);
    });

    it('rejects a negative price when updating a menu item', function () {
        Sanctum::actingAs($this->owner, ['*']);

        $this->putJson("/api/menu/items/{$this->item->id}", [
            'menu_category_id' => $this->category->id,
            'prices' => [['currency' => 'USD', 'price' => -5]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['prices.0.price']);

        expect($this->item->prices()->count())->toBe(0);
    });

    it('accepts a free (zero-priced) item', function () {
        Sanctum::actingAs($this->owner, ['*']);

        $this->postJson('/api/menu/items', [
            'menu_category_id' => $this->category->id,
            'translations' => [['locale' => 'en', 'name' => 'Tap water']],
            'prices' => [['currency' => 'USD', 'price' => 0]],
        ])->assertCreated();
    });

    it('rejects a menu category belonging to another restaurant', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $foreignCategory = MenuCategory::create(['tenant_id' => $this->otherTenant->id, 'sort_order' => 0, 'is_active' => true]);

        $this->postJson('/api/menu/items', [
            'menu_category_id' => $foreignCategory->id,
            'translations' => [['locale' => 'en', 'name' => 'Sneaky']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['menu_category_id']);
    });

    it('keeps an item that already has a negative price off the public menu and out of orders', function () {
        if (DB::getDriverName() === 'mysql') {
            $this->markTestSkipped('Fresh MySQL schema forbids legacy negative prices.');
        }

        $legacy = MenuItem::create(['tenant_id' => $this->tenant->id, 'menu_category_id' => $this->category->id, 'base_price' => 0, 'is_available' => true]);
        $legacy->prices()->create(['currency' => $this->tenant->default_currency ?? 'USD', 'price' => -5]);

        $menuIds = collect($this->getJson("/api/v1/public/{$this->tenant->slug}/menu")->assertOk()->json('data.items'))->pluck('id');
        expect($menuIds)->toContain($this->item->id)->not->toContain($legacy->id);

        Sanctum::actingAs($this->owner, ['*']);
        $order = $this->postJson("/api/tables/{$this->table->id}/open")->json('order');
        $this->postJson("/api/orders/{$order['id']}/items", ['items' => [
            ['menu_item_id' => $this->item->id, 'quantity' => 1],
            ['menu_item_id' => $legacy->id, 'quantity' => 1],
        ]])->assertUnprocessable();

        expect((float) Order::find($order['id'])->total)->toBe(0.0);
    });

    it('rejects a negative opening stock for an ingredient', function () {
        Sanctum::actingAs($this->owner, ['*']);

        $this->postJson('/api/ingredients', ['name' => 'Flour', 'unit' => 'kg', 'current_stock' => -3])
            ->assertUnprocessable()->assertJsonValidationErrors(['current_stock']);
    });
});

describe('order totals', function () {
    it('never saves an ordinary order with a negative total', function () {
        $order = Order::create([
            'tenant_id' => $this->tenant->id, 'type' => 'dine_in', 'source' => 'staff', 'status' => 'pending',
            'subtotal' => 0, 'total' => 0, 'currency' => 'USD', 'tracking_code' => 'ABCDEFGH',
        ]);

        expect(fn () => $order->update(['total' => -5]))->toThrow(ValidationException::class);
        expect((float) $order->fresh()->total)->toBe(0.0);
    });
});

describe('invoice numbers', function () {
    it('numbers each restaurant\'s invoices from its own sequence', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $first = sellAtTable($this);
        $second = sellAtTable($this);

        $otherOrder = Order::create([
            'tenant_id' => $this->otherTenant->id, 'type' => 'pickup', 'source' => 'online', 'status' => 'completed',
            'subtotal' => 4, 'total' => 4, 'currency' => 'USD', 'tracking_code' => 'OTHER001',
            'payment_status' => Order::PAYMENT_STATUS_PAID, 'paid_at' => now(),
        ]);

        expect(Order::find($first['id'])->invoice_number)->toBe(1)
            ->and(Order::find($second['id'])->invoice_number)->toBe(2)
            ->and($otherOrder->invoice_number)->toBe(1);
    });

    it('does not give an unpaid order an invoice number', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $order = $this->postJson("/api/tables/{$this->table->id}/open")->json('order');

        expect(Order::find($order['id'])->invoice_number)->toBeNull();
    });

    it('continues after the highest number an existing invoice of the restaurant shows', function () {
        $this->tenant->forceFill(['invoice_counter' => 41])->save();
        Sanctum::actingAs($this->owner, ['*']);

        $order = sellAtTable($this);

        expect(Order::find($order['id'])->invoice_number)->toBe(42);
    });
});

describe('invoice reversal', function () {
    it('reverses a paid invoice with a negated reversal invoice and records who, when and why', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $sale = sellAtTable($this, 2);

        $response = $this->postJson("/api/orders/{$sale['id']}/reverse", ['reason' => 'Customer was charged twice']);

        $response->assertCreated()
            ->assertJsonPath('reversal.total', '-20.000')
            ->assertJsonPath('reversal.reversal_of_order_id', $sale['id'])
            ->assertJsonPath('reversal.invoice_number', 2);

        $original = Order::find($sale['id']);
        expect($original->exists)->toBeTrue()
            ->and((float) $original->total)->toBe(20.0)
            ->and($original->reversed_by_user_id)->toBe($this->owner->id)
            ->and($original->reversal_reason)->toBe('Customer was charged twice')
            ->and($original->reversed_at)->not->toBeNull();

        expect((float) Order::where('tenant_id', $this->tenant->id)->where('payment_status', 'paid')->sum('total'))->toBe(0.0);

        $audit = AuditLog::where('action', 'invoice.reversed')->sole();
        expect($audit->user_id)->toBe($this->owner->id);
    });

    it('reverses an old invoice that still holds a negative-priced line, and only once', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $sale = sellAtTable($this);
        // A line sold before negative prices were blocked: 10.00 + (-5.00) = 5.00.
        // Production kept such rows, so its order_items price CHECK was skipped;
        // a fresh MySQL schema has the CHECK, where such a line cannot exist.
        if (DB::getDriverName() === 'mysql') {
            $this->markTestSkipped('Fresh MySQL schema forbids legacy negative-priced lines.');
        }
        OrderItem::create(['order_id' => $sale['id'], 'menu_item_id' => $this->item->id, 'name' => 'Legacy', 'unit_price' => -5, 'quantity' => 1, 'subtotal' => -5, 'collected_at' => now()]);
        Order::whereKey($sale['id'])->update(['subtotal' => 5, 'total' => 5]);

        $response = $this->postJson("/api/orders/{$sale['id']}/reverse", ['reason' => 'Test invoice']);

        $response->assertCreated()->assertJsonPath('reversal.total', '-5.000');
        $reversal = Order::with('items')->findOrFail($response->json('reversal.id'));
        expect($reversal->items->pluck('quantity')->all())->each->toBe(-1)
            ->and((float) $reversal->items->sum('subtotal'))->toBe(-5.0);

        $this->postJson("/api/orders/{$sale['id']}/reverse", ['reason' => 'Again'])->assertUnprocessable();
        expect(Order::where('reversal_of_order_id', $sale['id'])->count())->toBe(1);
    });

    it('leaves the invoice, the reversal and the invoice counter untouched when the reversal fails', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $sale = sellAtTable($this);
        $counterBefore = Tenant::find($this->tenant->id)->invoice_counter;
        OrderItem::creating(fn () => throw new RuntimeException('Simulated database failure'));

        $this->withoutExceptionHandling();
        expect(fn () => $this->postJson("/api/orders/{$sale['id']}/reverse", ['reason' => 'Will fail']))
            ->toThrow(RuntimeException::class);

        expect(Order::whereNotNull('reversal_of_order_id')->count())->toBe(0)
            ->and(Order::find($sale['id'])->reversed_at)->toBeNull()
            ->and(Tenant::find($this->tenant->id)->invoice_counter)->toBe($counterBefore)
            ->and(AuditLog::where('action', 'invoice.reversed')->count())->toBe(0);
    });

    it('requires a reason', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $sale = sellAtTable($this);

        $this->postJson("/api/orders/{$sale['id']}/reverse", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason']);
    });

    it('refuses to reverse the same invoice twice, or to reverse a reversal', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $sale = sellAtTable($this);
        $reversalId = $this->postJson("/api/orders/{$sale['id']}/reverse", ['reason' => 'Wrong table'])->json('reversal.id');

        $this->postJson("/api/orders/{$sale['id']}/reverse", ['reason' => 'Again'])->assertUnprocessable();
        $this->postJson("/api/orders/{$reversalId}/reverse", ['reason' => 'Undo'])->assertUnprocessable();

        expect(Order::whereNotNull('reversal_of_order_id')->count())->toBe(1);
    });

    it('refuses to reverse an unpaid order', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $order = $this->postJson("/api/tables/{$this->table->id}/open")->json('order');

        $this->postJson("/api/orders/{$order['id']}/reverse", ['reason' => 'Nope'])->assertUnprocessable();
    });

    it('no longer deletes paid invoices', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $sale = sellAtTable($this);

        $this->deleteJson("/api/orders/{$sale['id']}")->assertMethodNotAllowed();

        expect(Order::find($sale['id']))->not->toBeNull();
    });

    it('does not let a manager reverse an invoice', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $sale = sellAtTable($this);

        $manager = User::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Manager', 'email' => 'rev-manager@example.com',
            'password' => bcrypt('password'), 'is_active' => true,
        ]);
        $manager->assignRole('manager');
        Sanctum::actingAs($manager, ['*']);

        $this->postJson("/api/orders/{$sale['id']}/reverse", ['reason' => 'Mistake'])->assertForbidden();
    });

    it('does not let another restaurant reverse the invoice', function () {
        Sanctum::actingAs($this->owner, ['*']);
        $sale = sellAtTable($this);

        $otherOwner = User::create([
            'tenant_id' => $this->otherTenant->id, 'name' => 'Other Owner', 'email' => 'rev-other@example.com',
            'password' => bcrypt('password'), 'is_active' => true,
        ]);
        $otherOwner->assignRole('owner');
        Sanctum::actingAs($otherOwner, ['*']);

        $this->postJson("/api/orders/{$sale['id']}/reverse", ['reason' => 'Mine now'])->assertNotFound();
        expect(Order::withoutGlobalScopes()->find($sale['id'])->reversed_at)->toBeNull();
    });
});
